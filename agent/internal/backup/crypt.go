package backup

import (
	"bytes"
	"crypto/aes"
	"crypto/cipher"
	"crypto/pbkdf2"
	"crypto/rand"
	"crypto/sha256"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
)

// 发送到远程存储的备份副本会用 AES-256-GCM 加密，密钥由服务器的备份口令
// 派生（PBKDF2-SHA256），因此存储服务商既无法读取也无法修改它们。
// 文件由一个头部后跟若干块组成：
//
//	"SFXENC01" | 盐 (16) | 迭代次数 (uint32) | nonce 前缀 (4)
//	块：密文长度 (uint32) | 密文 (≤ 1 MiB + tag)
//
// 第 n 块使用 nonce 前缀后接 n (uint64) 进行封装，并以头部加一个
// "最后一块" 标志作为附加数据，因此块的顺序不能被调换、丢弃或截断
// 而不被读取方察觉。

const (
	encMagic      = "SFXENC01"
	encChunk      = 1 << 20
	encIterations = 600_000
	encHeaderLen  = len(encMagic) + 16 + 4 + 4
)

// ErrWrongPassphrase 在加密备份无法打开时返回。
var ErrWrongPassphrase = errors.New("the backup does not open with this passphrase, or it was changed")

func deriveKey(passphrase string, salt []byte, iter int) ([]byte, error) {
	return pbkdf2.Key(sha256.New, passphrase, salt, iter, 32)
}

// encryptWriter 将写入其中的内容封装后写入 w。
type encryptWriter struct {
	w      io.Writer
	aead   cipher.AEAD
	header []byte
	prefix []byte
	n      uint64
	buf    []byte
	closed bool
}

func newEncryptWriter(w io.Writer, passphrase string) (*encryptWriter, error) {
	header := make([]byte, encHeaderLen)
	copy(header, encMagic)
	salt := header[len(encMagic) : len(encMagic)+16]
	if _, err := rand.Read(salt); err != nil {
		return nil, err
	}
	binary.BigEndian.PutUint32(header[len(encMagic)+16:], encIterations)
	prefix := header[len(encMagic)+20:]
	if _, err := rand.Read(prefix); err != nil {
		return nil, err
	}
	aead, err := newAEAD(passphrase, salt, encIterations)
	if err != nil {
		return nil, err
	}
	if _, err := w.Write(header); err != nil {
		return nil, err
	}
	return &encryptWriter{w: w, aead: aead, header: header, prefix: prefix, buf: make([]byte, 0, encChunk)}, nil
}

func newAEAD(passphrase string, salt []byte, iter int) (cipher.AEAD, error) {
	key, err := deriveKey(passphrase, salt, iter)
	if err != nil {
		return nil, err
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	return cipher.NewGCM(block)
}

func (e *encryptWriter) nonce() []byte {
	nonce := make([]byte, 12)
	copy(nonce, e.prefix)
	binary.BigEndian.PutUint64(nonce[4:], e.n)
	e.n++
	return nonce
}

func (e *encryptWriter) seal(last bool) error {
	aad := append(append([]byte(nil), e.header...), 0)
	if last {
		aad[len(aad)-1] = 1
	}
	ct := e.aead.Seal(nil, e.nonce(), e.buf, aad)
	var l [4]byte
	binary.BigEndian.PutUint32(l[:], uint32(len(ct)))
	if _, err := e.w.Write(l[:]); err != nil {
		return err
	}
	if _, err := e.w.Write(ct); err != nil {
		return err
	}
	e.buf = e.buf[:0]
	return nil
}

func (e *encryptWriter) Write(p []byte) (int, error) {
	if e.closed {
		return 0, errors.New("write after close")
	}
	n := len(p)
	for len(p) > 0 {
		room := encChunk - len(e.buf)
		if room == 0 {
			if err := e.seal(false); err != nil {
				return n - len(p), err
			}
			continue
		}
		take := min(room, len(p))
		e.buf = append(e.buf, p[:take]...)
		p = p[take:]
	}
	return n, nil
}

// Close 写入最后一块（可能为空）。
func (e *encryptWriter) Close() error {
	if e.closed {
		return nil
	}
	e.closed = true
	return e.seal(true)
}

// decryptReader 读取由 encryptWriter 写入的文件。
type decryptReader struct {
	r      io.Reader
	aead   cipher.AEAD
	header []byte
	prefix []byte
	n      uint64
	plain  []byte
	done   bool
}

func newDecryptReader(r io.Reader, passphrase string) (*decryptReader, error) {
	header := make([]byte, encHeaderLen)
	if _, err := io.ReadFull(r, header); err != nil {
		return nil, errors.New("the file is not an encrypted Cpx backup")
	}
	if !bytes.Equal(header[:len(encMagic)], []byte(encMagic)) {
		return nil, errors.New("the file is not an encrypted Cpx backup")
	}
	iter := int(binary.BigEndian.Uint32(header[len(encMagic)+16:]))
	if iter < 100_000 || iter > 10_000_000 {
		return nil, errors.New("the encrypted backup's header is damaged")
	}
	aead, err := newAEAD(passphrase, header[len(encMagic):len(encMagic)+16], iter)
	if err != nil {
		return nil, err
	}
	return &decryptReader{r: r, aead: aead, header: header, prefix: header[len(encMagic)+20:]}, nil
}

func (d *decryptReader) next() error {
	var l [4]byte
	if _, err := io.ReadFull(d.r, l[:]); err != nil {
		return fmt.Errorf("the encrypted backup is cut off: %w", ErrWrongPassphrase)
	}
	size := binary.BigEndian.Uint32(l[:])
	if size < uint32(d.aead.Overhead()) || size > encChunk+uint32(d.aead.Overhead()) {
		return errors.New("the encrypted backup is damaged")
	}
	ct := make([]byte, size)
	if _, err := io.ReadFull(d.r, ct); err != nil {
		return fmt.Errorf("the encrypted backup is cut off: %w", ErrWrongPassphrase)
	}
	nonce := make([]byte, 12)
	copy(nonce, d.prefix)
	binary.BigEndian.PutUint64(nonce[4:], d.n)
	d.n++
	aad := append(append([]byte(nil), d.header...), 0)
	plain, err := d.aead.Open(nil, nonce, ct, aad)
	if err != nil {
		aad[len(aad)-1] = 1
		if plain, err = d.aead.Open(nil, nonce, ct, aad); err != nil {
			return ErrWrongPassphrase
		}
		d.done = true
		// 最后一块之后不应再有数据。
		var extra [1]byte
		if n, _ := d.r.Read(extra[:]); n > 0 {
			return errors.New("the encrypted backup has data after its end")
		}
	}
	d.plain = plain
	return nil
}

func (d *decryptReader) Read(p []byte) (int, error) {
	for len(d.plain) == 0 {
		if d.done {
			return 0, io.EOF
		}
		if err := d.next(); err != nil {
			return 0, err
		}
	}
	n := copy(p, d.plain)
	d.plain = d.plain[n:]
	return n, nil
}

// isEncrypted 报告文件开头是否为加密头部。
func isEncrypted(head []byte) bool { return bytes.HasPrefix(head, []byte(encMagic)) }

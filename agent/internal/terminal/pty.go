package terminal

import (
	"os"

	"golang.org/x/sys/unix"
)

// openPTY 返回一个新的伪终端：agent 读写的一端，以及
// shell 作为其终端的一端。
func openPTY() (master, slave *os.File, err error) {
	fd, err := unix.Open("/dev/ptmx", unix.O_RDWR|unix.O_NOCTTY|unix.O_CLOEXEC, 0)
	if err != nil {
		return nil, nil, err
	}
	if err := unix.IoctlSetPointerInt(fd, unix.TIOCSPTLCK, 0); err != nil {
		unix.Close(fd)
		return nil, nil, err
	}
	// 对端通过主端打开，绝不通过其 /dev/pts 路径，
	// 因此期间无法被替换。
	sfd, err := ptyPeer(fd)
	if err != nil {
		unix.Close(fd)
		return nil, nil, err
	}
	// 非阻塞使主端可被轮询，因此关闭它即可中断读取。
	if err := unix.SetNonblock(fd, true); err != nil {
		unix.Close(fd)
		unix.Close(sfd)
		return nil, nil, err
	}
	return os.NewFile(uintptr(fd), "/dev/ptmx"), os.NewFile(uintptr(sfd), "pty"), nil
}

// ptyPeer 打开终端一端；TIOCGPTPEER 以打开标志作为参数。
func ptyPeer(fd int) (int, error) {
	r, _, errno := unix.Syscall(unix.SYS_IOCTL, uintptr(fd), uintptr(unix.TIOCGPTPEER), uintptr(unix.O_RDWR|unix.O_NOCTTY|unix.O_CLOEXEC))
	if errno != 0 {
		return -1, errno
	}
	return int(r), nil
}

// resize 设置终端大小；shell 会收到 SIGWINCH。
func resize(master *os.File, cols, rows int) error {
	// Fd() 会让文件重新变为阻塞；Control 则不会。
	rc, err := master.SyscallConn()
	if err != nil {
		return err
	}
	var ierr error
	if err := rc.Control(func(fd uintptr) {
		ierr = unix.IoctlSetWinsize(int(fd), unix.TIOCSWINSZ, &unix.Winsize{Col: uint16(cols), Row: uint16(rows)})
	}); err != nil {
		return err
	}
	return ierr
}

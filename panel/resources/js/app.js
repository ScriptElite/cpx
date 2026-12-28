// 主题：跟随系统，除非用户通过顶部栏按钮选择了主题。
window.cpxToggleTheme = () => {
    const root = document.documentElement;
    const dark =
        root.dataset.theme === 'dark' ||
        (!root.dataset.theme && window.matchMedia('(prefers-color-scheme: dark)').matches);
    root.dataset.theme = dark ? 'light' : 'dark';
    try {
        localStorage.setItem('cpx-theme', root.dataset.theme);
    } catch {
        // 存储可能被阻止；此时该选择仅在当前页面有效。
    }
};

// 各布局 <head> 中的内联脚本会在整页加载时应用已存储的选择。
// wire:navigate 不会再次运行它：它会复制新页面的 <html> 属性，
// 从而丢弃 data-theme，页面因此回退到系统主题。在新页面换入后
// （绘制之前）立即恢复该选择，并在其他标签页更改时同样恢复。
const applyStoredTheme = () => {
    let theme = null;
    try {
        theme = localStorage.getItem('cpx-theme');
    } catch {
        // 存储被阻止：保持当前页面已显示的内容。
        return;
    }
    const root = document.documentElement;
    if (theme === 'light' || theme === 'dark') {
        root.dataset.theme = theme;
    } else {
        delete root.dataset.theme;
    }
};
document.addEventListener('livewire:navigating', (event) => event.detail.onSwap(applyStoredTheme));
document.addEventListener('livewire:navigated', applyStoredTheme);
window.addEventListener('storage', (event) => {
    if (event.key === 'cpx-theme') {
        applyStoredTheme();
    }
});

// 无法到达面板的 Livewire 请求（网络中断，或浏览器拒绝了
// 连接）会显示 <x-connection-lost>，而不是永远等待的按钮；
// 下一次成功的请求会将其隐藏。
// 登录结束后到达的请求会返回 419：Livewire 自带的“此页面已过期”
// 对话框为英文，且一旦关闭，页面就不再响应任何操作。重新加载一次，
// 让新页面获取当前令牌；若令牌持续不匹配，重新加载会无限循环，
// 因此之后只告知访客，让其自行刷新。
const watchConnection = () => {
    window.Livewire.interceptRequest(({ onFailure, onResponse, onError }) => {
        const tell = (ok) => window.dispatchEvent(new CustomEvent('cpx-connection', { detail: { ok } }));
        onFailure(() => tell(false));
        onResponse(() => tell(true));
        onError(({ response, preventDefault }) => {
            if (response.status !== 419) return;
            preventDefault();
            const key = 'cpx-last-419-reload';
            const now = Date.now();
            let last = 0;
            try { last = parseInt(sessionStorage.getItem(key) || '0', 10) || 0; } catch { /* 存储被阻止 */ }
            if (now - last < 5000) {
                window.dispatchEvent(new CustomEvent('cpx-session-expired'));
                return;
            }
            try { sessionStorage.setItem(key, String(now)); } catch { /* 存储被阻止 */ }
            window.location.reload();
        });
    });
};

// 长时间打开的面板标签页会超过登录超时（设置 → 常规，默认两小时），
// 下一次点击便会返回 419。读者工作时，每五分钟发送一个小请求
// 以保持会话；闲置的标签页仍会因超时结束。
const keepSessionAlive = () => {
    let lastUsed = Date.now();
    for (const name of ['pointerdown', 'keydown', 'focus']) {
        window.addEventListener(name, () => { lastUsed = Date.now(); }, { passive: true });
    }
    window.setInterval(() => {
        if (document.visibilityState !== 'visible' || Date.now() - lastUsed > 10 * 60 * 1000) return;
        fetch('/session/ping', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => {});
    }, 5 * 60 * 1000);
};
if (window.Livewire) {
    watchConnection();
} else {
    document.addEventListener('livewire:init', watchConnection);
}
keepSessionAlive();

// SSH 终端（xterm.js 本身仅在打开终端时才加载）。
import { webTerminal } from './terminal.js';
document.addEventListener('alpine:init', () => window.Alpine.data('webTerminal', webTerminal));

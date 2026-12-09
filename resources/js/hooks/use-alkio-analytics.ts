import { router } from '@inertiajs/react';
import { useEffect } from 'react';

/** Telas com dado pessoal ou de pagamento: nunca entram na análise de acessos. */
const IGNORED_PREFIXES = [
    '/checkout',
    '/meus-ingressos',
    '/minhas-fotos',
    '/entrar',
    '/definir-senha',
    '/fotos/pedido',
    '/settings',
    '/login',
    '/register',
];

function sessionId(): string {
    try {
        let id = sessionStorage.getItem('kena-sid');

        if (!id) {
            id = Math.random().toString(36).slice(2) + Date.now().toString(36);
            sessionStorage.setItem('kena-sid', id);
        }

        return id;
    } catch {
        return '';
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function send(path: string, referrer: string): void {
    if (IGNORED_PREFIXES.some((p) => path === p || path.startsWith(`${p}/`))) {
        return;
    }

    // Sem query string (pode ter e-mail, token ou código) e sem cookie próprio:
    // o Alkio guarda só o caminho, a sessão da aba e um hash do IP.
    void fetch('/alkio/api/analytics/pageview', {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify({
            path,
            referrer: referrer || null,
            session: sessionId() || null,
            device: window.matchMedia('(max-width: 767px)').matches
                ? 'mobile'
                : 'desktop',
        }),
    }).catch(() => undefined);
}

/** Conta as visitas do site público no módulo Analytics do Alkio (/alkio). */
export function useAlkioAnalytics(): void {
    useEffect(() => {
        let last = window.location.pathname;
        send(last, document.referrer);

        return router.on('navigate', (event) => {
            const path = new URL(event.detail.page.url, window.location.origin)
                .pathname;

            if (path === last) {
                return;
            }

            send(path, window.location.origin + last);
            last = path;
        });
    }, []);
}

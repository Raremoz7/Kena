import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Verdadeiro enquanto uma navegacao de pagina (GET para outra tela) esta em
 * andamento e demora mais que `delay` ms. Envios de formulario, recargas
 * parciais e visitas que preservam o estado ficam de fora: la a tela atual
 * deve continuar visivel.
 */
export function usePageNavigating(delay = 120): boolean {
    const [navigating, setNavigating] = useState(false);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const clear = () => {
            if (timer) {
                clearTimeout(timer);
                timer = undefined;
            }
        };

        const offStart = router.on('start', (event) => {
            const visit = event.detail.visit;

            if (
                visit.method !== 'get' ||
                visit.preserveState === true ||
                visit.async ||
                visit.only.length > 0
            ) {
                return;
            }

            clear();
            timer = setTimeout(() => setNavigating(true), delay);
        });
        const offFinish = router.on('finish', () => {
            clear();
            setNavigating(false);
        });

        return () => {
            clear();
            offStart();
            offFinish();
        };
    }, [delay]);

    return navigating;
}

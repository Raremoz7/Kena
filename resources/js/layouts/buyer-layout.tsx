import type { ReactNode } from 'react';
import { SkipLink } from '@/components/atoms/SkipLink';
import { PageSkeleton } from '@/components/molecules/PageSkeleton';
import { ActiveReservationBanner } from '@/components/organisms/ActiveReservationBanner';
import { Footer } from '@/components/organisms/Footer';
import { Header } from '@/components/organisms/Header';
import { useAlkioAnalytics } from '@/hooks/use-alkio-analytics';
import { usePageNavigating } from '@/hooks/use-page-navigating';
import { useFlashToasts } from '@/lib/veludo/use-flash-toasts';

/**
 * Shell das telas do comprador: header fixo (com a navegação, inclusive no
 * mobile), aviso de reserva em andamento, conteúdo e footer.
 */
export default function BuyerLayout({ children }: { children: ReactNode }) {
    useFlashToasts();
    useAlkioAnalytics();
    const navigating = usePageNavigating();

    return (
        <div className="flex min-h-dvh flex-col bg-bg">
            <SkipLink />
            <Header />
            <ActiveReservationBanner />
            <main id="conteudo" tabIndex={-1} className="flex-1 outline-none">
                {navigating ? <PageSkeleton variant="buyer" /> : children}
            </main>
            <Footer />
        </div>
    );
}

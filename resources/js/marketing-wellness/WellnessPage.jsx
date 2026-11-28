import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';
import { WellnessPhone, WellnessTimetable, WellnessBookingPreview, ClientExperiencePreview, WellnessPlansPreview } from './ProductPreviews';

export default function WellnessPage({ payload }) {
    const { images } = payload;
    const previews = {
        operations: <WellnessTimetable />,
        bookings: <WellnessBookingPreview image={images.booking} />,
        engagement: <ClientExperiencePreview image={images.engagement} />,
        payments: <WellnessPlansPreview />,
    };

    return <SolutionPage
        payload={payload}
        pageClass="ws-page studio-page"
        heroVisual={<PhotoHero image={images.hero} alt={t("Two clients sitting in meditation in a peaceful wellness studio")}><WellnessPhone /></PhotoHero>}
        previews={previews}
        closingVisual={<img className="studio-closing-photo" src={images.closing} alt={t("A client enjoying a gentle seated stretch in a sunlit wellness studio")} width="1400" height="2098" loading="lazy" decoding="async" />}
    />;
}

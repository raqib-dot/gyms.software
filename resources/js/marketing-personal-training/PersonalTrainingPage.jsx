import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';
import { SessionPhone, ClientsPreview, SessionPreview, ClientExperiencePreview, PackagesPreview } from './ProductPreviews';

export default function PersonalTrainingPage({ payload }) {
    const { images } = payload;
    const previews = {
        operations: <ClientsPreview />,
        bookings: <SessionPreview image={images.booking} />,
        engagement: <ClientExperiencePreview image={images.engagement} />,
        payments: <PackagesPreview />,
    };

    return <SolutionPage
        payload={payload}
        pageClass="pt-page"
        heroVisual={<PhotoHero image={images.hero} alt={t("A personal trainer guiding a client through a suspension exercise")}><SessionPhone /></PhotoHero>}
        previews={previews}
        closingVisual={<img className="pt-closing-photo" src={images.closing} alt={t("A personal trainer coaching a client through a dumbbell exercise")} width="1400" height="933" loading="lazy" decoding="async" />}
    />;
}

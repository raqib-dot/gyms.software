import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';
import { RidePhone, RideTimetable, RideBookingPreview, RiderExperiencePreview, RidePlansPreview } from './ProductPreviews';

export default function CyclingPage({ payload }) {
    const { images } = payload;
    const previews = {
        operations: <RideTimetable />,
        bookings: <RideBookingPreview image={images.booking} />,
        engagement: <RiderExperiencePreview image={images.engagement} />,
        payments: <RidePlansPreview />,
    };

    return <SolutionPage
        payload={payload}
        pageClass="cs-page studio-page"
        heroVisual={<PhotoHero image={images.hero} height={2218} alt={t("A rider exercising on a stationary bike beside bright studio windows")}><RidePhone /></PhotoHero>}
        previews={previews}
        closingVisual={<img className="studio-closing-photo" src={images.closing} alt={t("A rider stretching beside indoor cycling bikes under blue studio lights")} width="1400" height="2100" loading="lazy" decoding="async" />}
    />;
}

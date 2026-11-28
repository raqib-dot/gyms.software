import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';
import { BookingPhone, TimetablePreview, BookingPreview, CommunityPreview, MembershipPreview } from './ProductPreviews';

export default function YogaPage({ payload }) {
    const { images } = payload;
    const previews = {
        operations: <TimetablePreview />,
        bookings: <BookingPreview image={images.booking} />,
        engagement: <CommunityPreview image={images.community} />,
        payments: <MembershipPreview image={images.mats} />,
    };

    return <SolutionPage
        payload={payload}
        pageClass="ys-page"
        heroVisual={<PhotoHero image={images.hero} alt={t("A yoga class practising warrior poses in a bright studio")}><BookingPhone /></PhotoHero>}
        previews={previews}
        closingVisual={<img className="ys-closing-photo" src={images.closing} alt={t("A yoga instructor guiding a member through a standing pose")} width="1400" height="933" loading="lazy" decoding="async" />}
    />;
}

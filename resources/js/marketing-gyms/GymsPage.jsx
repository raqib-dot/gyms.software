import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';
import { PhonePreview, MembersPreview, CheckinPreview, EngagementPreview, PaymentPreview } from './ProductPreviews';

export default function GymsPage({ payload }) {
    const { images } = payload;
    const previews = {
        operations: <MembersPreview />,
        'check-ins': <CheckinPreview image={images.checkin} />,
        engagement: <EngagementPreview image={images.community} />,
        payments: <PaymentPreview image={images.equipment} />,
    };

    return <SolutionPage payload={payload} previews={previews} heroVisual={<PhotoHero image={images.hero} alt={t("A gym member training with dumbbells on the gym floor")}><PhonePreview memberPass={images.memberPass} /></PhotoHero>} />;
}

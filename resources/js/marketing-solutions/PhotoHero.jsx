import { t } from '../marketing-i18n/translate';
import React from 'react';

export default function PhotoHero({ image, alt, children, height = 933, caption = 'Illustrative mobile preview · sample data' }) {
    return <figure className="ig-hero-visual ig-photo-hero">
        <img className="ig-hero-photo" src={image} alt={t(alt)} width="1400" height={height} fetchPriority="high" decoding="async" />
        {t(children)}
        <figcaption>{t(caption)}</figcaption>
    </figure>;
}

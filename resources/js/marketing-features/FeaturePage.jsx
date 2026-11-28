import { t } from '../marketing-i18n/translate';
import React from 'react';
import SolutionPage from '../marketing-solutions/SolutionPage';
import PhotoHero from '../marketing-solutions/PhotoHero';

// Image-driven section visual for the marketing feature pages: a framed
// screenshot/photo with a caption, mirroring the ig-photo pattern.
export function SectionPhoto({ image, alt }) {
    return <figure className="mf-photo">
        <img src={image} alt={t(alt)} width="1400" height="1050" loading="lazy" decoding="async" />
        <figcaption>{t("Product preview")}</figcaption>
    </figure>;
}

// Generic feature page: hero screenshot via PhotoHero, one SectionPhoto per
// section that names an image (`section.image` keys into payload.images).
export default function FeaturePage({ payload, pageClass = 'mf-page' }) {
    const { copy, images } = payload;
    const previews = {};
    for (const section of copy.sections) {
        const image = section.image ? images[section.image] : null;
        if (image) previews[section.id] = <SectionPhoto image={image} alt={t(section.imageAlt ?? section.title)} />;
    }

    return <SolutionPage
        payload={payload}
        pageClass={pageClass}
        heroVisual={<PhotoHero image={images.hero} alt={t(copy.hero.imageAlt ?? copy.hero.title)} caption={t("Product preview")} />}
        previews={previews}
        closingVisual={images.closing
            ? <img className="mf-closing-photo" src={images.closing} alt={t(copy.closing.imageAlt ?? '')} width="1400" height="933" loading="lazy" decoding="async" />
            : undefined}
    />;
}

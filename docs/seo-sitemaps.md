# SEO sitemaps

The public marketing site exposes an XML sitemap index at
`https://gyms.software/sitemap.xml`. The existing `public/robots.txt` advertises
this URL. After deployment, submit this index in the Sitemaps report for the
gyms.software property in Google Search Console and in Bing Webmaster Tools.

| Sitemap | Contents | URLs with 17 languages |
| --- | --- | ---: |
| `/sitemap-pages.xml` | Home, pricing, customers, contact, legal pages | 119 |
| `/sitemap-features.xml` | Feature overview and nine feature pages | 170 |
| `/sitemap-solutions.xml` | Solutions overview and nine solution pages | 170 |
| `/sitemap-resources.xml` | Resources, help center, about | 51 |
| `/sitemap-blog.xml` | Blog index and three articles | 68 |

The 578 URLs use the same named routes and locale codes as the site's canonical
links. Each page lists all language alternatives, including itself, and an
`x-default` URL for the configured supported fallback language. Unprefixed
redirects, `/plans` aliases, downloads, account pages, kiosks, private dashboards,
tenant pages and checkout flows are excluded.

These platform sitemaps return 404 on client nodes, tenant domains and unknown
hosts. A gym's own host serves a separate `/sitemap.xml`, on any node, once the
gym's website is published: the home page plus each page visitors can open
(facilities, classes, memberships, contact), in every language. `public/robots.txt`
is one static file for every host, so it does not advertise the gym sitemap; a
gym owner submits `https://<their domain>/sitemap.xml` in Search Console.

All sitemaps render on request, so no scheduled generator or static XML export is needed.
The existing deployment process must refresh Laravel's route/config/view caches
when shipping these files, as it does for other route and configuration changes.

To add an indexable marketing page, register its localized route and add that
route name to the appropriate section in `config/sitemap.php`. Languages come
from `config/localization.php`. The sitemap coverage test compares the generated
URLs with the public routes to catch omissions and duplicates.

`lastmod` is deliberately omitted: these pages do not have an authoritative
content modification timestamp. Request time and deployment time are not content
updates. Add it only when reliable page-specific dates are available. Google
ignores `changefreq` and `priority`, so these are also omitted.

Validation (PowerShell, isolated database):

```powershell
$env:DB_CONNECTION='sqlite'
$env:DB_DATABASE=':memory:'
php vendor/bin/phpunit tests/Feature/SitemapIndexTest.php tests/Feature/SitemapAndRobotsTest.php
```

References:
- [Google: build and submit a sitemap](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap)
- [Google: localized page versions](https://developers.google.com/search/docs/specialty/international/localized-versions)
- [Sitemap protocol](https://www.sitemaps.org/protocol.html)

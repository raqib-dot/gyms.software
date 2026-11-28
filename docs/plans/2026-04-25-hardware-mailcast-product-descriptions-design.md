# Hardware Mailcast Product Descriptions Design

**Goal:** Let software admins design rich hardware product descriptions with Mailcast while keeping the `/hardware` catalog cards uniform for gym owners.

**Approach:** Store rich product details on `shop_products` as rendered HTML plus Mailcast editor state. Keep `short_description` as plain card copy. Add a dedicated admin product details editor page so the Mailcast canvas has enough space, then expose those details on `/hardware` through a modal that renders the HTML in a sandboxed iframe.

**Data Flow:** Admin edits rich details on the admin node. The internal hardware catalog API includes the rendered HTML, child nodes hydrate it into product objects, and `/hardware` opens the details modal from that hydrated data.

**Testing:** Cover admin storage, admin editor links, local owner rendering, and child-node catalog hydration of `description_html`.

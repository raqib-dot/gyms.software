# Platform Catalogue — September 2026 (canonical price data)

This file is the single source of truth for the new plan and add-on pricing.
All implementation work MUST use these exact numbers.

## Plans (per gym)

Format per currency: MONTHLY / YEARLY (yearly = total per year, billed annually).

### BASIC
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 50 | 500 |
| EUR | 59 | 590 |
| USD | 68 | 680 |
| CAD | 94 | 940 |
| AED | 248 | 2480 |
| AUD | 95 | 950 |
| NZD | 117 | 1170 |
| SGD | 86 | 860 |
| HKD | 528 | 5280 |
| INR | 6500 | 65000 |

### SCALE
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 250 | 2500 |
| EUR | 292 | 2920 |
| USD | 337 | 3370 |
| CAD | 469 | 4690 |
| AED | 1237 | 12370 |
| AUD | 472 | 4720 |
| NZD | 585 | 5850 |
| SGD | 429 | 4290 |
| HKD | 2639 | 26390 |
| INR | 32300 | 323000 |

### PRO
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 420 | 4200 |
| EUR | 490 | 4900 |
| USD | 567 | 5670 |
| CAD | 788 | 7880 |
| AED | 2078 | 20780 |
| AUD | 793 | 7930 |
| NZD | 982 | 9820 |
| SGD | 720 | 7200 |
| HKD | 4436 | 44360 |
| INR | 54300 | 543000 |

## Add-ons

Format per currency: MONTHLY / YEARLY.

### Extra Kiosks Including POS (key: `extra_kiosk`, per kiosk, variable quantity)
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 19 | 190 |
| EUR | 23 | 230 |
| USD | 26 | 260 |
| CAD | 36 | 360 |
| AED | 94 | 940 |
| AUD | 36 | 360 |
| NZD | 45 | 450 |
| SGD | 33 | 330 |
| HKD | 201 | 2010 |
| INR | 2500 | 25000 |

### POS Terminal (key: `pos`, one terminal, fixed quantity) — priced 14 October 2026
USD 99 a month converted at the rates the tables above use for the other add-ons, rounded
to whole units, yearly at ten times monthly (migration 2026_10_14_130000). More POS
terminals are bought as Extra Kiosks, one terminal per kiosk.

| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 73 | 730 |
| EUR | 86 | 860 |
| USD | 99 | 990 |
| CAD | 137 | 1370 |
| AED | 361 | 3610 |
| AUD | 138 | 1380 |
| NZD | 170 | 1700 |
| SGD | 125 | 1250 |
| HKD | 768 | 7680 |
| INR | 9500 | 95000 |

### Your own domain + Pick a design (key: `custom_website`)
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 49 | 490 |
| EUR | 58 | 580 |
| USD | 66 | 660 |
| CAD | 92 | 920 |
| AED | 243 | 2430 |
| AUD | 93 | 930 |
| NZD | 115 | 1150 |
| SGD | 84 | 840 |
| HKD | 518 | 5180 |
| INR | 6400 | 64000 |

### QR Access (BYOD Required) (key: `qr_access`)
Note: yearly == monthly for all currencies except INR, exactly as specified by the owner.
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 16 | 16 |
| EUR | 19 | 19 |
| USD | 22 | 22 |
| CAD | 30 | 30 |
| AED | 80 | 80 |
| AUD | 31 | 31 |
| NZD | 38 | 38 |
| SGD | 28 | 28 |
| HKD | 169 | 169 |
| INR | 2100 | 21000 |

### Fingerprint Access (Fingerprint Scanner Required + Internet Connection) (key: `fingerprint_access`)
Same numbers as QR Access: 16/19/22/30/80/31/38/28/169 monthly, INR 2100; yearly identical to monthly except INR 21000.

### RFID Access (Internet Required + Custom App) (key: `rfid_access`)
Same numbers as QR Access: 16/19/22/30/80/31/38/28/169 monthly, INR 2100; yearly identical to monthly except INR 21000.

### Custom App Price (Android + iOS + Web) (key: `branded_app`)
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 250 | 2500 |
| EUR | 292 | 2920 |
| USD | 337 | 3370 |
| CAD | 469 | 4690 |
| AED | 1237 | 12370 |
| AUD | 472 | 4720 |
| NZD | 584 | 5840 |
| SGD | 429 | 4290 |
| HKD | 2638 | 26380 |
| INR | 32300 | 323000 |

### Telephone Management App (key: `telephone_app`, NEW)
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 250 | 2500 |
| EUR | 292 | 2920 |
| USD | 337 | 3370 |
| CAD | 469 | 4690 |
| AED | 1237 | 12370 |
| AUD | 472 | 4720 |
| NZD | 584 | 5840 |
| SGD | 429 | 4290 |
| HKD | 2638 | 26380 |
| INR | 32300 | 323000 |

### Classes (key: `classes`)
Added on 2 October 2026 at the Basic plan's price point, so these are the same numbers as the BASIC table above.
| Currency | Monthly | Yearly |
|---|---|---|
| GBP | 50 | 500 |
| EUR | 59 | 590 |
| USD | 68 | 680 |
| CAD | 94 | 940 |
| AED | 248 | 2480 |
| AUD | 95 | 950 |
| NZD | 117 | 1170 |
| SGD | 86 | 860 |
| HKD | 528 | 5280 |
| INR | 6500 | 65000 |

## Policy decisions

- Supported currencies (PlatformCurrency::SUPPORTED, already extended): GBP, EUR, USD, CAD, AED, AUD, NZD, SGD, HKD, INR. Default/base remains USD.
- Plans: the public catalogue shrinks from six tiers to three (BASIC, SCALE, PRO). The retired tiers (starter, growth, business) stay in the DB with is_active=true but is_public=false so existing subscribers keep billing and managing their subscriptions, but the tiers disappear from all marketing/signup surfaces. Their prices do not change.
- Plan features/limits are unchanged — only pricing and the public tier set change.
- Add-ons keep their existing keys; labels/descriptions/prices are updated per above. `telephone_app` is new. The `pos` row was left untouched in September (still functional; POS is marketed as included with Extra Kiosks) and priced in all ten currencies on 14 October 2026 (table above). The `classes` row was left untouched in September and has been priced in all ten currencies since 2 October 2026 (table above); its label and description are unchanged.
- Add-ons gain yearly pricing (yearly addon subscription items on yearly plans). The previous "add-ons are monthly only" exclusion is removed.
- Stripe price IDs: old IDs are archived into legacy_stripe_price_ids (packages) so existing subscriptions remain matchable. New Stripe prices are created by the `platform:sync-stripe-catalogue` artisan command and written back to the DB. When an add-on or plan is repriced, the command creates a new Stripe price and moves the lookup key onto it; the old Stripe price stays active, so a gym already subscribed to it keeps paying the old amount until it presses Update on that add-on or switches between monthly and yearly billing. Either action moves the gym onto the new price. The billing page shows the new catalogue price to every gym, including the ones still paying the old amount.
- A reprice is not live until the sync has run. Deploying only runs the migration, which changes the amounts shown and blanks the Stripe price id of every price that changed. Until the ids are back, a gym cannot buy that add-on, and a gym that already has it cannot switch between monthly and yearly billing. Straight after the deploy, on the admin node: run `php artisan platform:sync-stripe-catalogue --dry-run` and check the rows it lists, then run `php artisan platform:sync-stripe-catalogue` and check that the repriced rows read `created` or `created (replaced price_...)` and the summary ends `errors=0`. Client nodes copy the admin node's catalogue about every five minutes, so they pick up the new ids without anyone running anything on them.
- Onboarding commitment fee: GBP £9.99 base, converted at mid-September 2026 rates and rounded up to the next .99 — EUR €11.99, USD $13.99, CAD CA$18.99, AED 49.99, AUD A$18.99, NZD NZ$23.99, SGD S$17.99, HKD HK$105.99, INR ₹1,299. Centralised in `App\Support\Billing\OnboardingCommitmentFee`.

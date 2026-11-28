# Request for Quotation — Gym Sign-In / Registration Kiosk Terminals

| | |
|---|---|
| **RFQ reference** | GS-KIOSK-2026-01 |
| **Issued by** | Gyms Software — [company legal name, address] |
| **Contact** | [name, email, phone] |
| **Issue date** | 13 August 2026 |
| **Quotation deadline** | [date] |
| **Validity required** | Quotations must remain valid for at least 60 days |

---

## 1. Purpose

We are asking for quotations for touchscreen kiosk terminals. The kiosks will be installed in gyms and run our own web-based sign-in and registration application. We supply and install the software; you supply the hardware.

We intend to order sample units first, test our software on them, and then place volume orders for the models that pass.

## 2. What the kiosk does (product context)

Understanding how the kiosk is used will help you quote the right configuration.

**Sign-in.** A member walks up and signs in one of three ways:

- typing a 5-digit PIN on an on-screen keypad,
- holding a QR code (on their phone or membership card) up to the front camera,
- placing a finger on a USB fingerprint reader.

On each sign-in the front camera also takes a photo of the person, so staff can later check who actually used a PIN or code.

**Registration.** A new member can join at the kiosk: they type their details on screen, confirm their email with a one-time code, have their photo taken by the front camera, enrol a fingerprint (three captures), and pay by card through a secure web page shown on the kiosk screen. No physical card reader is involved.

The same hardware is also deployed for check-out, class booking, and point-of-sale duties — the software differs, the hardware does not (except the optional receipt printer for point-of-sale positions).

The application is a web app. On Android it runs inside our own WebView wrapper app; on Windows it runs in Chrome or Edge in kiosk mode. **The screen layout is landscape only** — the software displays a "rotate device" message if mounted portrait.

## 3. Scope of supply

Please quote for:

1. **Base kiosk unit** — touchscreen computer meeting section 4.
2. **Mounting options** — countertop stand, wall mount, and floor-standing pedestal, priced separately.
3. **Fingerprint reader option** — integrated or externally mounted DigitalPersona / HID U.are.U 4500 (see 4.4), priced separately.
4. **Receipt printer option** — 80 mm thermal printer for point-of-sale positions only, priced separately.
5. **Spares** — power supplies, fixings, and any consumables.

Estimated quantities: **[qty] sample units**, followed by an initial order of **[qty] units** and a forecast of **[qty] units per year**. Please provide price breaks at [50 / 100 / 250] units.

## 4. Detailed requirements

Priority key: **R** = required (a quote that fails this will not be considered), **P** = preferred (scores better in evaluation), **O** = optional (quote if available).

### 4.1 Display and touch

| ID | Requirement | Priority |
|----|-------------|----------|
| D1 | Screen size between 10.1" and 15.6" diagonal. State the sizes you offer; we may order more than one size. | R |
| D2 | Landscape orientation. The unit and all mounts must hold the screen in landscape. | R |
| D3 | Capacitive multi-touch that registers reliably with slightly sweaty fingers. | R |
| D4 | Resolution at least 1280 × 800. | R |
| D5 | Resolution 1920 × 1080. | P |
| D6 | Brightness at least 300 cd/m². | P |
| D7 | Toughened front glass that tolerates daily wiping with disinfectant cleaning products. | R |

### 4.2 Compute and operating system

We will accept Android units (preferred) or Windows units. Quote whichever you offer; both is fine.

**Option A — Android (preferred)**

| ID | Requirement | Priority |
|----|-------------|----------|
| A1 | Android 11 or newer. | R |
| A2 | System WebView based on Chromium 90 or newer, and updatable (via Google Play or a vendor-supplied update channel). Our app runs in the WebView and uses its camera and barcode-detection features. | R |
| A3 | We can install our own APKs by sideloading or MDM without vendor approval or unlock fees. | R |
| A4 | Supports a dedicated-device / kiosk lockdown mode (device-owner provisioning, screen pinning, or a vendor lockdown tool) so members cannot leave our app. Our app does not lock the launcher itself. | R |
| A5 | At least 3 GB RAM and 32 GB storage. | R |
| A6 | USB host support: at least one USB-A port (or OTG adapter included) that can power and enumerate a DigitalPersona U.are.U 4500 fingerprint reader. | R |
| A7 | Powers on automatically when mains power returns after an outage. | R |
| A8 | Supports scheduled reboot (built-in setting or via MDM). | P |
| A9 | Google Play services present. | P |

**Option B — Windows**

| ID | Requirement | Priority |
|----|-------------|----------|
| B1 | Windows 10 or 11 (Pro or IoT), x86-64. | R |
| B2 | At least 4 GB RAM and a 64 GB SSD. | R |
| B3 | Runs the DigitalPersona legacy (non-WBF) driver for the U.are.U 4500 reader. We run a small local service on the machine that talks to the reader; this needs the legacy driver, not the Windows built-in biometric framework. | R |
| B4 | We can configure auto-login and launch Chrome/Edge in kiosk mode on boot. | R |
| B5 | Powers on automatically when mains power returns. | R |

### 4.3 Camera

| ID | Requirement | Priority |
|----|-------------|----------|
| CA1 | Front-facing camera on the same side as the screen, framing the face of a person standing in front of the unit. | R |
| CA2 | At least 2 MP / 720p. Our software downscales every image to 640 × 480 before upload, so a modest sensor is acceptable — but it must produce a recognisable face photo and read a phone-screen QR code under indoor gym lighting. | R |
| CA3 | Camera accessible to the browser/WebView through the standard web camera interface (getUserMedia). No proprietary SDK required to reach it. | R |
| CA4 | Autofocus or a fixed focus suited to reading a QR code held roughly 10–40 cm from the camera. | R |

### 4.4 Fingerprint reader (option)

| ID | Requirement | Priority |
|----|-------------|----------|
| F1 | Reader must be the DigitalPersona / HID **U.are.U 4500** (USB vendor ID 0x05BA, product ID 0x000A), or you must demonstrate on a sample that your alternative works with our software unchanged. Our software supports this reader specifically, on both Android (USB) and Windows (legacy driver). | R |
| F2 | Quote both variants if you can: (a) reader integrated into the enclosure with the sensor window exposed, (b) reader mounted externally in a small housing with a cable pass-through. | R |
| F3 | Sensor window positioned at a natural hand height for a standing adult and protected from knocks. | R |

### 4.5 Connectivity

| ID | Requirement | Priority |
|----|-------------|----------|
| N1 | Wi-Fi, 2.4 GHz and 5 GHz. | R |
| N2 | Wired RJ45 Ethernet port. Our software has no offline mode, so a stable connection matters; wired is what we recommend to gyms. | P |
| N3 | Power over Ethernet (PoE/PoE+) as a powering option. | O |
| N4 | No cellular modem required. Do not include one in the base price. | — |

### 4.6 Audio

| ID | Requirement | Priority |
|----|-------------|----------|
| S1 | Built-in speaker loud enough for short confirmation and error sounds to be heard in a gym. | R |

### 4.7 Enclosure and mounting

| ID | Requirement | Priority |
|----|-------------|----------|
| E1 | All power, USB, and OS navigation buttons hidden from members (behind the enclosure or a lockable cover). | R |
| E2 | Cable routing concealed through the mount or pedestal. | R |
| E3 | Openings only where needed: camera, speaker, and (where ordered) fingerprint sensor window. | R |
| E4 | Front surfaces tolerate daily wiping with gym disinfectant. | R |
| E5 | Passive or quiet cooling adequate for 24/7 operation with the screen always on. | R |
| E6 | Wall mount uses a standard VESA pattern. | P |
| E7 | Floor pedestal stable enough not to tip when a member leans on the screen. | R |

### 4.8 Power and duty cycle

| ID | Requirement | Priority |
|----|-------------|----------|
| P1 | Rated for 24/7 operation with the display permanently on. Our software holds a screen wake lock; the display never sleeps during opening hours. | R |
| P2 | Mains plug and PSU for [UK BS 1363 / specify regions]. | R |
| P3 | Automatic power-on after a power cut (also listed under A7/B5). | R |

### 4.9 Environment and compliance

| ID | Requirement | Priority |
|----|-------------|----------|
| V1 | Indoor use in a warm, humid gym environment; operating range at least 0–40 °C. | R |
| V2 | CE and UKCA marked; RoHS compliant. Provide certificates with your quote. [Adjust for your target markets.] | R |
| V3 | FCC certification. | O |

### 4.10 Explicitly not required

To keep quotes comparable, please do **not** add these to the base price:

- **Payment card reader.** Card payments happen on screen through a secure web page; no card-present hardware is used.
- **NFC / RFID reader.** Our software does not currently use one. If your unit includes NFC anyway, mention it in the datasheet but do not price a special module.
- **Printer on sign-in units.** Printing is only for the point-of-sale option (section 3, item 4) and uses standard operating-system printing to an 80 mm thermal printer — no proprietary printer SDK.
- **Cellular modem.**

## 5. Software installation and provisioning (for your information)

- You ship hardware only. We install our own app (Android APK or Windows browser configuration) unless we later agree a pre-loaded image with you.
- On-site pairing is done by scanning QR codes shown on a staff computer, using the kiosk's own front camera. No per-device registration with you is needed, and we do not bind licences to MAC addresses or serial numbers.
- Sample units must let us complete this full flow: install our app, read a QR code with the camera, sign in with the on-screen PIN pad, capture a photo, and (on fingerprint-optioned samples) enrol and match a fingerprint.

## 6. What your quotation must include

1. Unit prices at the quantity breaks in section 3, per model and screen size offered.
2. Prices for each mounting option, the fingerprint reader option (both variants under F2), and the receipt printer option.
3. Sample availability: price, lead time, and whether sample cost is credited against a volume order.
4. Production lead time from purchase order at each quantity break.
5. Warranty terms — minimum 12 months; state the RMA process and turnaround time.
6. Spare parts availability commitment (we prefer 3 years or longer).
7. Datasheets, photographs, and dimensioned drawings for every quoted model and mount.
8. Copies of CE / UKCA / RoHS certificates.
9. Minimum order quantity, payment terms, and Incoterms (please quote [DAP destination / specify]).

## 7. Evaluation

We will shortlist on compliance with the required (R) items and on price, then order samples from up to [number] vendors. Volume orders go to vendors whose samples pass hands-on testing with our software — in particular camera QR reading, photo capture, fingerprint reader operation, and kiosk lockdown.

## 8. Timeline

| Milestone | Date |
|---|---|
| Questions from vendors due | [date] |
| Quotations due | [date] |
| Shortlist and sample orders | [date] |
| Sample evaluation complete | [date] |
| Initial volume order | [date] |

Questions and quotations to: **[name, email]**.

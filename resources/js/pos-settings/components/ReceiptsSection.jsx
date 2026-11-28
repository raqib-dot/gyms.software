import React, { useRef, useState } from 'react';
import { ImageOff, Upload } from 'lucide-react';
import { Banner, Button, Card, Field, Select, TextArea, TextInput, Toggle } from './bits';
import { csrfToken, send } from '../api';

/**
 * Receipt setup.
 *
 * What is saved here is what a till prints, including when it is offline — the
 * whole block travels to the device, logo and all, which is why the logo has a
 * size limit and the preview shows exactly what comes out.
 */
export default function ReceiptsSection({ payload, onPayload, onToast }) {
    const receipt = payload.receipt;
    const [form, setForm] = useState(() => ({ ...receipt }));
    const [logoFile, setLogoFile] = useState(null);
    const [removeLogo, setRemoveLogo] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const fileRef = useRef(null);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    const submit = async () => {
        setSaving(true);
        setError(null);

        const body = new FormData();
        body.append('print_company_details', form.printCompanyDetails ? '1' : '0');
        body.append('company_name', form.companyName ?? '');
        body.append('company_address', form.companyAddress ?? '');
        body.append('company_telephone', form.companyTelephone ?? '');
        body.append('vat_number', form.vatNumber ?? '');
        body.append('footer_text', form.footerText ?? '');
        body.append('print_logo', form.printLogo ? '1' : '0');
        body.append('paper_size', form.paperSize);
        body.append('show_tax', form.showTax ? '1' : '0');
        body.append('remove_logo', removeLogo ? '1' : '0');
        body.append('_token', csrfToken());

        if (logoFile) {
            body.append('logo', logoFile);
        }

        try {
            const response = await send(payload.urls.receiptsUpdate, { form: body });
            setLogoFile(null);
            setRemoveLogo(false);
            if (fileRef.current) {
                fileRef.current.value = '';
            }
            onPayload(response.payload);
            setForm({ ...response.payload.receipt });
            onToast('success', response.message ?? 'Receipt setup saved.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setSaving(false);
        }
    };

    const previewName = (form.companyName || '').trim() || receipt.fallbacks.companyName;
    const previewAddress = (form.companyAddress || '').trim() || receipt.fallbacks.companyAddress;
    const previewPhone = (form.companyTelephone || '').trim() || receipt.fallbacks.companyTelephone;
    const previewLogo = removeLogo ? null : (logoFile ? URL.createObjectURL(logoFile) : receipt.logoUrl);

    return (
        <div className="ps-two-up">
            <Card title="What a receipt says" sub="The same words print at the desk and show on the emailed copy.">
                {error && <Banner tone="error">{error}</Banner>}

                <Toggle
                    id="ps-rc-details"
                    checked={form.printCompanyDetails}
                    onChange={(value) => set('printCompanyDetails', value)}
                    label="Print the gym's details at the top"
                    sub="Name, address, phone and VAT number."
                />

                <div className="ps-grid">
                    <Field label="Name on the receipt" htmlFor="ps-rc-name" hint={`Blank uses "${receipt.fallbacks.companyName}".`}>
                        <TextInput id="ps-rc-name" value={form.companyName} onChange={(value) => set('companyName', value)} maxLength={120} />
                    </Field>
                    <Field label="Phone" htmlFor="ps-rc-phone" hint={receipt.fallbacks.companyTelephone ? `Blank uses ${receipt.fallbacks.companyTelephone}.` : 'Optional.'}>
                        <TextInput id="ps-rc-phone" value={form.companyTelephone} onChange={(value) => set('companyTelephone', value)} maxLength={40} />
                    </Field>
                    <Field label="Address" htmlFor="ps-rc-address" wide hint="One line, the way it should read on paper.">
                        <TextInput id="ps-rc-address" value={form.companyAddress} onChange={(value) => set('companyAddress', value)} maxLength={255} />
                    </Field>
                    <Field label="VAT number" htmlFor="ps-rc-vat" hint="Left blank, no VAT line prints.">
                        <TextInput id="ps-rc-vat" value={form.vatNumber} onChange={(value) => set('vatNumber', value)} maxLength={40} />
                    </Field>
                    <Field label="Paper size" htmlFor="ps-rc-paper" hint="58mm is the small roll, 80mm the wide one.">
                        <Select
                            id="ps-rc-paper"
                            value={form.paperSize}
                            onChange={(value) => set('paperSize', value)}
                            options={payload.options.paperSizes.map((size) => ({ value: size, label: size }))}
                        />
                    </Field>
                    <Field label="Footer" htmlFor="ps-rc-footer" wide hint="A line or two at the bottom. Leave blank for none.">
                        <TextArea id="ps-rc-footer" value={form.footerText} onChange={(value) => set('footerText', value)} maxLength={300} />
                    </Field>
                </div>

                <Toggle
                    id="ps-rc-show-tax"
                    checked={form.showTax}
                    onChange={(value) => set('showTax', value)}
                    label="Show tax on its own line"
                    sub="Off shows prices with tax already in them and no tax line. A till can be set differently on the Tills page."
                />

                <div className="ps-logo">
                    <Toggle
                        id="ps-rc-logo"
                        checked={form.printLogo}
                        onChange={(value) => set('printLogo', value)}
                        label="Print a logo at the top"
                        sub="Receipt printers print in black and white, so a simple mark works best."
                    />
                    <div className="ps-logo-row">
                        <input
                            ref={fileRef}
                            id="ps-rc-logo-file"
                            className="ps-file"
                            type="file"
                            accept="image/png,image/jpeg,image/webp"
                            onChange={(event) => {
                                setLogoFile(event.target.files?.[0] ?? null);
                                setRemoveLogo(false);
                            }}
                        />
                        <label className="ps-btn ps-btn--plain" htmlFor="ps-rc-logo-file">
                            <Upload size={15} aria-hidden="true" />
                            <span>{logoFile ? logoFile.name : 'Choose a picture'}</span>
                        </label>
                        {(receipt.hasLogo || logoFile) && !removeLogo && (
                            <Button
                                icon={ImageOff}
                                onClick={() => {
                                    setLogoFile(null);
                                    setRemoveLogo(true);
                                    if (fileRef.current) {
                                        fileRef.current.value = '';
                                    }
                                }}
                            >
                                Remove logo
                            </Button>
                        )}
                        {removeLogo && <span className="ps-hint">The logo goes when you save.</span>}
                    </div>
                </div>

                <div className="ps-form-foot">
                    <Button variant="primary" busy={saving} onClick={submit}>Save receipt setup</Button>
                </div>
            </Card>

            <Card title="Preview" sub="Roughly what comes out of the printer.">
                <div className={`ps-receipt ps-receipt--${form.paperSize === '58mm' ? 'narrow' : 'wide'}`}>
                    {form.printLogo && previewLogo && <img className="ps-receipt-logo" src={previewLogo} alt="" />}
                    {form.printCompanyDetails && (
                        <>
                            <p className="ps-receipt-name">{previewName}</p>
                            {previewAddress && <p className="ps-receipt-line">{previewAddress}</p>}
                            {previewPhone && <p className="ps-receipt-line">Tel: {previewPhone}</p>}
                            {form.vatNumber && <p className="ps-receipt-line">VAT: {form.vatNumber}</p>}
                        </>
                    )}
                    <hr />
                    <p className="ps-receipt-row"><span>Receipt #1042</span><span>Today</span></p>
                    <hr className="ps-receipt-soft" />
                    <p className="ps-receipt-row"><span>2 × Protein bar</span><span>{payload.gym.currencySymbol}5.00</span></p>
                    <p className="ps-receipt-row"><span>1 × Water 500ml</span><span>{payload.gym.currencySymbol}1.20</span></p>
                    <hr className="ps-receipt-soft" />
                    <p className="ps-receipt-row"><span>Subtotal</span><span>{payload.gym.currencySymbol}{form.showTax ? '5.17' : '6.20'}</span></p>
                    {form.showTax && <p className="ps-receipt-row"><span>Tax</span><span>{payload.gym.currencySymbol}1.03</span></p>}
                    <p className="ps-receipt-row ps-receipt-total"><span>TOTAL</span><span>{payload.gym.currencySymbol}6.20</span></p>
                    <hr />
                    {(form.footerText || '').split('\n').filter(Boolean).map((line, index) => (
                        <p className="ps-receipt-footer" key={index}>{line}</p>
                    ))}
                </div>
            </Card>
        </div>
    );
}

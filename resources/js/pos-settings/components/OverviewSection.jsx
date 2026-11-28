import React from 'react';
import { CreditCard, Monitor, Package, Printer, ReceiptText } from 'lucide-react';
import { Banner, Card } from './bits';

function Stat({ icon: Icon, value, label, sub, href }) {
    const body = (
        <>
            <span className="ps-stat-icon" aria-hidden="true"><Icon size={17} /></span>
            <strong className="ps-stat-value">{value}</strong>
            <span className="ps-stat-label">{label}</span>
            {sub && <span className="ps-stat-sub">{sub}</span>}
        </>
    );

    return href ? <a className="ps-stat" href={href}>{body}</a> : <div className="ps-stat">{body}</div>;
}

export default function OverviewSection({ payload }) {
    const { setup, urls } = payload;
    const notReady = setup.registers === 0 || setup.productsOnSale === 0;

    return (
        <>
            {notReady && (
                <Banner>
                    {setup.registers === 0
                        ? 'There is no till yet. Add one on the Tills page, then staff can open the day on it.'
                        : 'Nothing is on the till yet. Put a product on sale and it shows up on the screen straight away.'}
                </Banner>
            )}

            <Card title="How the till is set up" sub="A quick look at what is ready and what is still missing.">
                <div className="ps-stats">
                    <Stat
                        icon={Package}
                        value={setup.productsOnSale}
                        label="On the till"
                        sub={`${setup.productsTotal} product${setup.productsTotal === 1 ? '' : 's'} in all`}
                        href={urls.products}
                    />
                    <Stat
                        icon={Monitor}
                        value={setup.registers}
                        label="Tills"
                        sub={`${setup.activeRegisters} in use`}
                        href={urls.registers}
                    />
                    <Stat icon={Printer} value={setup.printers} label="Printers" sub="Switched on" href={urls.printers} />
                    <Stat icon={CreditCard} value={setup.readers} label="Card readers" sub="Registered with Stripe" />
                </div>
            </Card>

            <Card title="Where things are set" sub="Each page saves on its own, so you can do one at a time.">
                <ul className="ps-links">
                    <li>
                        <a href={urls.registers}>
                            <Monitor size={16} aria-hidden="true" />
                            <span><strong>Tills</strong>Name each desk, set its float, and point it at a reader and a printer.</span>
                        </a>
                    </li>
                    <li>
                        <a href={urls.receipts}>
                            <ReceiptText size={16} aria-hidden="true" />
                            <span><strong>Receipts</strong>What prints at the top and bottom, the VAT number, and the paper size.</span>
                        </a>
                    </li>
                    <li>
                        <a href={urls.paymentMethods}>
                            <CreditCard size={16} aria-hidden="true" />
                            <span><strong>Payment methods</strong>What each till offers, and whether it asks before taking cash.</span>
                        </a>
                    </li>
                    <li>
                        <a href={urls.printers}>
                            <Printer size={16} aria-hidden="true" />
                            <span><strong>Printers</strong>The receipt printers this gym can print to.</span>
                        </a>
                    </li>
                    <li>
                        <a href={urls.products}>
                            <Package size={16} aria-hidden="true" />
                            <span><strong>Products</strong>What is for sale, what it costs, and how much is left.</span>
                        </a>
                    </li>
                </ul>
            </Card>
        </>
    );
}

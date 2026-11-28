import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ArrowUp, ChevronDown, Delete } from './icons';

/**
 * The kiosk terminals have no hardware keyboard, so members type on Android's
 * own one — and it slides up over the bottom half of the screen, hiding the
 * rest of the form and the button that finishes it. Nothing on the page
 * scrolls, so the form simply dead-ends there.
 *
 * This is the kiosk's own keyboard instead. It is part of the page, so the
 * form area shrinks to make room for it rather than disappearing behind it,
 * the field being typed into is always scrolled into view, and its Next key
 * walks the member through the form without them having to reach a button
 * that may be off-screen.
 */

export type KioskKeyboardLayout = 'letters' | 'alphanumeric' | 'email' | 'numeric' | 'phone';

/**
 * `native` hands the control back to the OS — date inputs draw their own picker.
 *
 * `scan` is for fields a barcode or QR wedge types into. Those scanners present
 * as a USB keyboard, and `readonly` — the thing that actually holds Android's
 * IME down — swallows their characters before they reach state, so a scan does
 * nothing at all on the touch terminal the kiosk is built for. A `scan` field
 * keeps the on-screen pad (staff can still type a code by hand) but stays
 * writable so the wedge can deliver its keystrokes.
 */
export type KioskFieldKeyboard = KioskKeyboardLayout | 'native' | 'scan';

export const KIOSK_KEYBOARD_ATTR = 'data-kiosk-keyboard';

type FieldElement = HTMLInputElement | HTMLTextAreaElement;

/**
 * inputmode="none" is meant to keep the system keyboard down, and the kiosk's
 * WebView ignores it — both keyboards came up at once, Android's covering the
 * form under ours. A readonly field is the one thing every Android build agrees
 * not to raise a keyboard for, and it does not stop us writing the value
 * ourselves, so that is what actually does the work on a touchscreen.
 *
 * Only on a touchscreen, though: readonly would also lock out a physical
 * keyboard, and staff open these pages on desktops.
 */
let touchTerminal: boolean | null = null;

const isTouchTerminal = (): boolean => {
    if (touchTerminal === null) {
        touchTerminal = typeof window !== 'undefined'
            && (window.matchMedia?.('(pointer: coarse)').matches === true || (navigator?.maxTouchPoints ?? 0) > 0);
    }

    return touchTerminal;
};

/**
 * Spread onto any kiosk text field that should use this keyboard. Autofill
 * stays off: these are shared terminals, and the last member's details must not
 * be offered to the next one.
 */
export const kioskKeyboardField = (layout: KioskFieldKeyboard = 'letters') => (
    layout === 'native'
        ? {
            autoComplete: 'off',
            autoCorrect: 'off',
            spellCheck: false,
        }
        : layout === 'scan'
            ? {
                // Still discoverable by the on-screen keyboard, but writable.
                'data-kiosk-keyboard': 'alphanumeric',
                autoComplete: 'off',
                autoCapitalize: 'none',
                autoCorrect: 'off',
                spellCheck: false,
            }
            : {
                'data-kiosk-keyboard': layout,
                inputMode: 'none' as const,
                readOnly: isTouchTerminal(),
                autoComplete: 'off',
                autoCapitalize: 'none',
                autoCorrect: 'off',
                spellCheck: false,
            }
);

const FIELD_SELECTOR = `[${KIOSK_KEYBOARD_ATTR}]`;

/* The gap kept between the field and the top of the keyboard, and the room
   left above it for the field's own label. */
const BOTTOM_GUTTER = 20;
const TOP_GUTTER = 96;

const isFieldElement = (node: unknown): node is FieldElement => (
    node instanceof HTMLInputElement || node instanceof HTMLTextAreaElement
);

const managedField = (node: unknown): FieldElement | null => (
    isFieldElement(node) && node.hasAttribute(KIOSK_KEYBOARD_ATTR) ? node : null
);

const layoutOf = (field: FieldElement): KioskKeyboardLayout => {
    const raw = (field.getAttribute(KIOSK_KEYBOARD_ATTR) || '').trim();
    return raw === 'email' || raw === 'numeric' || raw === 'phone' || raw === 'alphanumeric' ? raw : 'letters';
};

const openFields = (): FieldElement[] => (
    Array.from(document.querySelectorAll<FieldElement>(FIELD_SELECTOR))
        // getClientRects is the honest "is it on the screen" test — offsetParent
        // lies about anything inside a fixed overlay, which is where the QR
        // field lives.
        .filter((field) => !field.disabled && field.getClientRects().length > 0)
);

/* Only a handful of input types will hand back a caret; email and number throw
   on setSelectionRange, so those get typed at the end of the value instead. */
const CARET_TYPES = new Set(['', 'text', 'search', 'tel', 'url', 'password']);

const supportsCaret = (field: FieldElement): boolean => (
    field instanceof HTMLTextAreaElement || CARET_TYPES.has(field.type)
);

const readCaret = (field: FieldElement): { start: number; end: number } => {
    // Nobody can tap into a readonly field to place a caret, so whatever it
    // reports is an accident of focus — type at the end instead.
    if (!field.readOnly && supportsCaret(field)) {
        const { selectionStart: start, selectionEnd: end } = field;
        if (typeof start === 'number' && typeof end === 'number') {
            return { start, end };
        }
    }

    return { start: field.value.length, end: field.value.length };
};

const setCaret = (field: FieldElement, position: number): void => {
    if (!supportsCaret(field)) {
        return;
    }

    try {
        field.setSelectionRange(position, position);
    } catch {
        /* The input type refuses a caret — the value still landed. */
    }
};

/**
 * Controlled React inputs ignore a plain `field.value = x`; going through the
 * prototype setter and dispatching `input` is what makes onChange fire.
 */
const writeValue = (field: FieldElement, value: string, caret: number): void => {
    const prototype = field instanceof HTMLTextAreaElement
        ? HTMLTextAreaElement.prototype
        : HTMLInputElement.prototype;
    const setter = Object.getOwnPropertyDescriptor(prototype, 'value')?.set;

    if (setter) {
        setter.call(field, value);
    } else {
        field.value = value;
    }

    field.dispatchEvent(new Event('input', { bubbles: true }));
    setCaret(field, caret);
    // React puts the caret back at the end when it re-renders the field.
    window.requestAnimationFrame(() => setCaret(field, caret));
};

const applyMaxLength = (field: FieldElement, value: string): string => {
    const limit = field.maxLength;
    return limit > 0 && value.length > limit ? value.slice(0, limit) : value;
};

const scrollParentOf = (field: FieldElement): HTMLElement | null => {
    let node = field.parentElement;

    while (node) {
        const overflowY = window.getComputedStyle(node).overflowY;
        if ((overflowY === 'auto' || overflowY === 'scroll') && node.scrollHeight > node.clientHeight) {
            return node;
        }
        node = node.parentElement;
    }

    return document.getElementById('kiosk-react-root');
};

/** Nudge the field clear of the keyboard, and of the header above it. */
const ensureFieldVisible = (field: FieldElement, keyboardHeight: number): void => {
    const scroller = scrollParentOf(field);
    if (!scroller) {
        return;
    }

    const fieldBox = field.getBoundingClientRect();
    const scrollerBox = scroller.getBoundingClientRect();
    const safeTop = scrollerBox.top + TOP_GUTTER;
    const safeBottom = Math.min(scrollerBox.bottom, window.innerHeight - keyboardHeight) - BOTTOM_GUTTER;

    let delta = 0;
    if (fieldBox.bottom > safeBottom) {
        delta = fieldBox.bottom - safeBottom;
    } else if (fieldBox.top < safeTop) {
        delta = fieldBox.top - safeTop;
    }

    if (delta !== 0) {
        // Instant, not smooth: the field has to be in the clear by the time the
        // next key is pressed, and these boards animate badly.
        scroller.scrollBy({ top: delta });
    }
};

/** What to call the field in the keyboard's own caption strip. */
const fieldCaption = (field: FieldElement): string => {
    const ariaLabel = (field.getAttribute('aria-label') || '').trim();
    if (ariaLabel) {
        return ariaLabel;
    }

    const labelled = field.labels && field.labels.length > 0
        ? (field.labels[0].textContent || '').trim()
        : '';
    if (labelled) {
        return labelled;
    }

    return (field.placeholder || '').trim();
};

type KeyDef = {
    /** The character typed, or '' for a key that does something else. */
    char?: string;
    action?: 'backspace' | 'shift' | 'symbols' | 'letters' | 'space' | 'next' | 'clear' | 'hide';
    label?: string;
    grow?: number;
    variant?: 'modifier' | 'primary';
};

type KeyRow = {
    keys: KeyDef[];
    /** Half-key indent, the way a real keyboard staggers its middle row. */
    inset?: boolean;
    /** A helper strip rather than a typing row, so it sits shorter. */
    shortcuts?: boolean;
};

const char = (value: string): KeyDef => ({ char: value });

const LETTER_ROWS: KeyRow[] = [
    { keys: 'qwertyuiop'.split('').map(char) },
    { keys: 'asdfghjkl'.split('').map(char), inset: true },
    {
        keys: [
            { action: 'shift', label: 'Shift', grow: 1.5, variant: 'modifier' },
            ...'zxcvbnm'.split('').map(char),
            { action: 'backspace', label: 'Delete', grow: 1.5, variant: 'modifier' },
        ],
    },
    {
        keys: [
            { action: 'symbols', label: '?123', grow: 1.6, variant: 'modifier' },
            char('-'),
            { action: 'space', label: 'Space', grow: 4.4 },
            char('.'),
            { action: 'next', label: 'Next', grow: 2.2, variant: 'primary' },
        ],
    },
];

const SYMBOL_ROWS: KeyRow[] = [
    { keys: '1234567890'.split('').map(char) },
    { keys: ['-', '/', ':', ';', '(', ')', '£', '$', '&', '@'].map(char) },
    { keys: ['#', '+', '=', '.', ',', '?', '!', "'", '"'].map(char).concat([{ action: 'backspace', label: 'Delete', variant: 'modifier' }]) },
    {
        keys: [
            { action: 'letters', label: 'ABC', grow: 1.6, variant: 'modifier' },
            char('_'),
            { action: 'space', label: 'Space', grow: 4.4 },
            char('*'),
            { action: 'next', label: 'Next', grow: 2.2, variant: 'primary' },
        ],
    },
];

const EMAIL_SHORTCUTS: KeyRow = {
    shortcuts: true,
    keys: [char('@'), char('.'), char('.com'), char('.co.uk')],
};

/* Postcodes, house numbers, QR codes and product codes are letters and digits
   in the same breath — sending those through the ?123 page every few
   characters is the kind of thing that makes people give up on a form. */
const DIGIT_STRIP: KeyRow = { keys: '1234567890'.split('').map(char) };

const digitRows = (layout: 'numeric' | 'phone'): KeyRow[] => [
    { keys: ['1', '2', '3'].map(char) },
    { keys: ['4', '5', '6'].map(char) },
    { keys: ['7', '8', '9'].map(char) },
    {
        keys: [
            layout === 'phone' ? char('+') : { action: 'clear', label: 'Clear', variant: 'modifier' },
            char('0'),
            { action: 'backspace', label: 'Delete', variant: 'modifier' },
        ],
    },
    { keys: [{ action: 'next', label: 'Next', variant: 'primary' }] },
];

// The kiosk boards are slow, so a key paints its own press straight onto the
// DOM node rather than waiting for React — the same trick the PIN pad uses.
const flashKey = (key: HTMLButtonElement): void => {
    key.classList.add('is-pressed');
    window.setTimeout(() => key.classList.remove('is-pressed'), 110);
};

const keyLabel = (key: KeyDef): string => {
    if (key.action === 'space') return 'Space';
    if (key.action === 'backspace') return 'Delete the last character';
    if (key.action === 'shift') return 'Capital letters';
    if (key.action === 'symbols') return 'Numbers and symbols';
    if (key.action === 'letters') return 'Letters';
    if (key.action === 'clear') return 'Clear the field';
    if (key.action === 'next') return key.label || 'Next';
    return key.char || '';
};

export const KioskKeyboard = (): React.ReactElement | null => {
    const [field, setField] = useState<FieldElement | null>(null);
    const [mode, setMode] = useState<'letters' | 'symbols'>('letters');
    const [shift, setShift] = useState<'off' | 'on' | 'lock'>('off');
    const [preview, setPreview] = useState('');
    const [height, setHeight] = useState(0);
    const panelRef = useRef<HTMLDivElement | null>(null);
    const heightRef = useRef(0);
    // The keys read the field from this ref, not from state. Two taps can land
    // in the same frame on a slow board, and the second must not still be
    // typing into the field the first one moved on from.
    const fieldRef = useRef<FieldElement | null>(null);

    const shiftRef = useRef<'off' | 'on' | 'lock'>('off');

    const applyField = useCallback((next: FieldElement | null) => {
        fieldRef.current = next;
        setField(next);
    }, []);

    // Shift is read the same way, for the same reason: the first letter after
    // Next has to arrive capitalised even if React has not re-rendered yet.
    const applyShift = useCallback((next: 'off' | 'on' | 'lock') => {
        shiftRef.current = next;
        setShift(next);
    }, []);

    const layout = field ? layoutOf(field) : 'letters';
    const isDigits = layout === 'numeric' || layout === 'phone';

    const close = useCallback(() => {
        fieldRef.current?.blur();
        applyField(null);
    }, [applyField]);

    const openFor = useCallback((target: FieldElement) => {
        applyField(target);
        setPreview(target.value);
        setMode('letters');
        // Names and addresses start with a capital; email addresses do not.
        applyShift(layoutOf(target) === 'letters' && target.value === '' ? 'on' : 'off');
    }, [applyField, applyShift]);

    /* Opening: a tap on a managed field. Closing: focus landing anywhere that
       is neither another managed field nor the keyboard itself. */
    useEffect(() => {
        const onFocusIn = (event: FocusEvent) => {
            const target = managedField(event.target);
            if (target) {
                openFor(target);
                return;
            }

            if (panelRef.current?.contains(event.target as Node)) {
                return;
            }

            applyField(null);
        };

        document.addEventListener('focusin', onFocusIn);
        return () => document.removeEventListener('focusin', onFocusIn);
    }, [applyField, openFor]);

    /* Mirror the field into the caption strip, and let go of it if the screen
       swaps it out from under us. */
    useEffect(() => {
        if (!field) {
            return undefined;
        }

        const sync = () => setPreview(field.value);
        field.addEventListener('input', sync);

        const observer = new MutationObserver(() => {
            if (!field.isConnected) {
                applyField(null);
            }
        });
        observer.observe(document.body, { childList: true, subtree: true });

        return () => {
            field.removeEventListener('input', sync);
            observer.disconnect();
        };
    }, [applyField, field]);

    /* Reserve the keyboard's height in the page so the form scrolls above it
       instead of hiding behind it. */
    useEffect(() => {
        const panel = panelRef.current;
        const root = document.documentElement;

        if (!field || !panel) {
            root.style.removeProperty('--kiosk-keyboard-height');
            document.body.classList.remove('kiosk-keyboard-open');
            heightRef.current = 0;
            setHeight(0);
            return undefined;
        }

        const measure = () => {
            const next = panel.offsetHeight;
            if (next === heightRef.current) {
                return;
            }
            heightRef.current = next;
            root.style.setProperty('--kiosk-keyboard-height', `${next}px`);
            setHeight(next);
        };

        document.body.classList.add('kiosk-keyboard-open');
        measure();

        const observer = new ResizeObserver(measure);
        observer.observe(panel);

        return () => {
            observer.disconnect();
            root.style.removeProperty('--kiosk-keyboard-height');
            document.body.classList.remove('kiosk-keyboard-open');
            heightRef.current = 0;
        };
    }, [field]);

    /* Once the page has made room, bring the field into the space that is left.
       The effect above has already set the padding, and measuring the field
       forces the layout, so there is nothing to wait for. */
    useEffect(() => {
        if (!field || height === 0) {
            return;
        }

        ensureFieldVisible(field, height);
    }, [field, height]);

    const focusNext = useCallback(() => {
        const current = fieldRef.current;
        if (!current) {
            return;
        }

        const fields = openFields();
        const next = fields[fields.indexOf(current) + 1];

        if (!next) {
            close();
            return;
        }

        next.focus();
        // Don't wait to be told: focusin is what normally opens the keyboard,
        // but moving on is our own decision and it has to be immediate.
        openFor(next);
    }, [close, openFor]);

    const type = useCallback((text: string) => {
        const target = fieldRef.current;
        if (!target) {
            return;
        }

        const { start, end } = readCaret(target);
        const next = applyMaxLength(target, `${target.value.slice(0, start)}${text}${target.value.slice(end)}`);
        writeValue(target, next, Math.min(start + text.length, next.length));
    }, []);

    const backspace = useCallback(() => {
        const target = fieldRef.current;
        if (!target) {
            return;
        }

        const { start, end } = readCaret(target);

        if (start !== end) {
            writeValue(target, `${target.value.slice(0, start)}${target.value.slice(end)}`, start);
            return;
        }

        if (start === 0) {
            return;
        }

        writeValue(target, `${target.value.slice(0, start - 1)}${target.value.slice(start)}`, start - 1);
    }, []);

    const press = useCallback((key: KeyDef) => {
        if (typeof key.char === 'string') {
            const shifted = shiftRef.current !== 'off';
            type(shifted ? key.char.toUpperCase() : key.char);
            if (shiftRef.current === 'on') {
                applyShift('off');
            }
            return;
        }

        switch (key.action) {
            case 'space':
                type(' ');
                break;
            case 'backspace':
                backspace();
                break;
            case 'clear':
                if (fieldRef.current) {
                    writeValue(fieldRef.current, '', 0);
                }
                break;
            case 'shift': {
                const current = shiftRef.current;
                applyShift(current === 'off' ? 'on' : current === 'on' ? 'lock' : 'off');
                break;
            }
            case 'symbols':
                setMode('symbols');
                break;
            case 'letters':
                setMode('letters');
                break;
            case 'next':
                focusNext();
                break;
            case 'hide':
                close();
                break;
            default:
                break;
        }
    }, [applyShift, backspace, close, focusNext, type]);

    // Read fresh every render rather than memoised: a step can grow a field
    // while the keyboard is open (the guest form's "other reason"), and a stale
    // "Done" would put the keyboard away with fields still empty.
    const isLastField = (() => {
        if (!field) {
            return true;
        }
        const fields = openFields();
        return fields.indexOf(field) === fields.length - 1;
    })();

    const rows = useMemo<KeyRow[]>(() => {
        if (isDigits) {
            return digitRows(layout as 'numeric' | 'phone');
        }

        if (mode === 'symbols') {
            return SYMBOL_ROWS;
        }

        if (layout === 'email') {
            return [EMAIL_SHORTCUTS, ...LETTER_ROWS];
        }

        return layout === 'alphanumeric' ? [DIGIT_STRIP, ...LETTER_ROWS] : LETTER_ROWS;
    }, [isDigits, layout, mode]);

    if (!field) {
        return null;
    }

    const caption = fieldCaption(field);
    const nextLabel = isLastField ? 'Done' : 'Next';

    return createPortal(
        <div
            ref={panelRef}
            className={`kiosk-kb${isDigits ? ' is-digits' : ''}`}
            role="group"
            aria-label="On-screen keyboard"
            onContextMenu={(event) => event.preventDefault()}
        >
            <div className="kiosk-kb-bar">
                <div className="kiosk-kb-caption">
                    <span className="kiosk-kb-caption-label">{caption || 'Typing'}</span>
                    <span className="kiosk-kb-caption-value">{preview || '—'}</span>
                </div>
                <button
                    type="button"
                    className="kiosk-kb-hide"
                    aria-label="Hide the keyboard"
                    onPointerDown={(event) => {
                        event.preventDefault();
                        close();
                    }}
                >
                    <ChevronDown className="h-5 w-5" aria-hidden="true" />
                    Hide
                </button>
            </div>

            {rows.map((row, rowIndex) => (
                <div
                    key={rowIndex}
                    className={[
                        'kiosk-kb-row',
                        row.inset ? 'is-inset' : '',
                        row.shortcuts ? 'is-shortcuts' : '',
                    ].filter(Boolean).join(' ')}
                >
                    {row.keys.map((key, keyIndex) => {
                        const label = key.action === 'next' ? nextLabel : key.label ?? key.char ?? '';
                        const shifted = shift !== 'off' && typeof key.char === 'string';

                        return (
                            <button
                                key={`${rowIndex}-${keyIndex}-${label}`}
                                type="button"
                                aria-label={key.action === 'next' ? nextLabel : keyLabel(key)}
                                className={[
                                    'kiosk-kb-key',
                                    key.variant === 'modifier' ? 'is-modifier' : '',
                                    key.variant === 'primary' ? 'is-primary' : '',
                                    key.action === 'shift' && shift !== 'off' ? 'is-active' : '',
                                    key.action === 'shift' && shift === 'lock' ? 'is-locked' : '',
                                ].filter(Boolean).join(' ')}
                                style={key.grow ? { flexGrow: key.grow } : undefined}
                                onPointerDown={(event) => {
                                    // pointerdown, not click: the character lands on
                                    // touch-down, and the field keeps focus.
                                    event.preventDefault();
                                    flashKey(event.currentTarget);
                                    press(key);
                                }}
                            >
                                {key.action === 'backspace' ? (
                                    <Delete className="h-6 w-6" aria-hidden="true" />
                                ) : key.action === 'shift' ? (
                                    <ArrowUp className="h-6 w-6" aria-hidden="true" />
                                ) : shifted ? (
                                    (key.char as string).toUpperCase()
                                ) : (
                                    label
                                )}
                            </button>
                        );
                    })}
                </div>
            ))}
        </div>,
        document.body,
    );
};

export default KioskKeyboard;

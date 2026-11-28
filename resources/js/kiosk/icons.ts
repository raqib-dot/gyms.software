/**
 * The kiosk's icons, re-exported from lucide-react's per-icon modules.
 *
 * Importing from the 'lucide-react' barrel put the whole shared 635-icon
 * chunk (~84 KB) on the kiosk's boot path to use ~39 of them — pure download
 * and parse cost on the weak kiosk boards. Deep imports let the bundler put
 * just these icons in the kiosk's own small chunk; vite.config.js reads THIS
 * file to decide which icon modules that chunk holds, so adding an icon here
 * is the whole job.
 *
 * File names are the icon's kebab-case name, except where the barrel name is
 * an alias — those import the CANONICAL module (Fingerprint →
 * fingerprint-pattern, Globe2 → earth, HelpCircle → circle-question-mark,
 * Home → house, Loader2 → loader-circle). The alias files that match the
 * kebab name do exist, but they only re-export the canonical module, which
 * would slip past the chunk rule and drag the whole shared icon chunk back
 * onto the kiosk's boot path.
 */
export { default as ArrowLeft } from 'lucide-react/dist/esm/icons/arrow-left.js';
export { default as ArrowRight } from 'lucide-react/dist/esm/icons/arrow-right.js';
export { default as ArrowUp } from 'lucide-react/dist/esm/icons/arrow-up.js';
export { default as BadgeCheck } from 'lucide-react/dist/esm/icons/badge-check.js';
export { default as Building2 } from 'lucide-react/dist/esm/icons/building-2.js';
export { default as CalendarDays } from 'lucide-react/dist/esm/icons/calendar-days.js';
export { default as Camera } from 'lucide-react/dist/esm/icons/camera.js';
export { default as Check } from 'lucide-react/dist/esm/icons/check.js';
export { default as ChevronDown } from 'lucide-react/dist/esm/icons/chevron-down.js';
export { default as ChevronRight } from 'lucide-react/dist/esm/icons/chevron-right.js';
export { default as CircleCheck } from 'lucide-react/dist/esm/icons/circle-check.js';
export { default as CircleUserRound } from 'lucide-react/dist/esm/icons/circle-user-round.js';
export { default as Clock } from 'lucide-react/dist/esm/icons/clock.js';
export { default as CreditCard } from 'lucide-react/dist/esm/icons/credit-card.js';
export { default as Delete } from 'lucide-react/dist/esm/icons/delete.js';
export { default as DoorOpen } from 'lucide-react/dist/esm/icons/door-open.js';
export { default as Fingerprint } from 'lucide-react/dist/esm/icons/fingerprint-pattern.js';
export { default as Globe2 } from 'lucide-react/dist/esm/icons/earth.js';
export { default as Grip } from 'lucide-react/dist/esm/icons/grip.js';
export { default as HardHat } from 'lucide-react/dist/esm/icons/hard-hat.js';
export { default as Headphones } from 'lucide-react/dist/esm/icons/headphones.js';
export { default as HelpCircle } from 'lucide-react/dist/esm/icons/circle-question-mark.js';
export { default as Home } from 'lucide-react/dist/esm/icons/house.js';
export { default as IdCard } from 'lucide-react/dist/esm/icons/id-card.js';
export { default as Loader2 } from 'lucide-react/dist/esm/icons/loader-circle.js';
export { default as LockKeyhole } from 'lucide-react/dist/esm/icons/lock-keyhole.js';
export { default as LogOut } from 'lucide-react/dist/esm/icons/log-out.js';
export { default as Mail } from 'lucide-react/dist/esm/icons/mail.js';
export { default as MapPin } from 'lucide-react/dist/esm/icons/map-pin.js';
export { default as MessageSquare } from 'lucide-react/dist/esm/icons/message-square.js';
export { default as MessageSquareMore } from 'lucide-react/dist/esm/icons/message-square-more.js';
export { default as Minus } from 'lucide-react/dist/esm/icons/minus.js';
export { default as Nfc } from 'lucide-react/dist/esm/icons/nfc.js';
export { default as Phone } from 'lucide-react/dist/esm/icons/phone.js';
export { default as Plus } from 'lucide-react/dist/esm/icons/plus.js';
export { default as QrCode } from 'lucide-react/dist/esm/icons/qr-code.js';
export { default as ReceiptText } from 'lucide-react/dist/esm/icons/receipt-text.js';
export { default as RotateCcw } from 'lucide-react/dist/esm/icons/rotate-ccw.js';
export { default as Search } from 'lucide-react/dist/esm/icons/search.js';
export { default as ScanBarcode } from 'lucide-react/dist/esm/icons/scan-barcode.js';
export { default as ShieldCheck } from 'lucide-react/dist/esm/icons/shield-check.js';
export { default as ShoppingCart } from 'lucide-react/dist/esm/icons/shopping-cart.js';
export { default as Siren } from 'lucide-react/dist/esm/icons/siren.js';
export { default as Star } from 'lucide-react/dist/esm/icons/star.js';
export { default as Truck } from 'lucide-react/dist/esm/icons/truck.js';
export { default as Trash2 } from 'lucide-react/dist/esm/icons/trash-2.js';
export { default as User } from 'lucide-react/dist/esm/icons/user.js';
export { default as UserPlus } from 'lucide-react/dist/esm/icons/user-plus.js';
export { default as Users } from 'lucide-react/dist/esm/icons/users.js';
export { default as Wallet } from 'lucide-react/dist/esm/icons/wallet.js';
export { default as X } from 'lucide-react/dist/esm/icons/x.js';
export { default as Zap } from 'lucide-react/dist/esm/icons/zap.js';

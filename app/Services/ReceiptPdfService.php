<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The member's receipt as a PDF, for "Attach a PDF to receipts" under
 * Settings > Payments. Built from the same receipt data as the page the
 * member opens from the portal.
 */
class ReceiptPdfService
{
    /**
     * @param  array<string, mixed>  $receipt  from PaymentService::generateReceipt()
     * @return string|null the PDF, or null when it could not be made
     */
    public function render(Payment $payment, array $receipt): ?string
    {
        if (! class_exists(\Dompdf\Dompdf::class) || ! class_exists(\Dompdf\Options::class)) {
            return null;
        }

        try {
            $options = new \Dompdf\Options;
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('isHtml5ParserEnabled', true);
            $options->set('isRemoteEnabled', false);

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml(view('payments.receipt-pdf', [
                'payment' => $payment,
                'receipt' => $receipt,
            ])->render());
            $dompdf->setPaper('a5');
            $dompdf->render();

            $pdf = (string) $dompdf->output();

            return str_starts_with($pdf, '%PDF') ? $pdf : null;
        } catch (\Throwable $e) {
            Log::warning('Receipt PDF could not be made', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    public function filename(array $receipt): string
    {
        $number = Str::slug((string) ($receipt['receipt_number'] ?? 'receipt'));

        return ($number !== '' ? 'receipt-'.$number : 'receipt').'.pdf';
    }
}

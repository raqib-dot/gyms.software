<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\Gym;
use App\Models\PosPrinter;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\Transaction;
use App\Services\Pos\PosSnapshotService;
use App\Services\PosSettingsPayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Setting the tills up: registers, receipts, tenders and printers.
 *
 * Two audiences share this controller. The /pos/settings screens are for
 * whoever runs the gym, and need the settings permission. The printer
 * endpoints under /pos/register/{register} are for the cashier standing at the
 * till — they only need to be allowed on that till, because choosing which
 * printer the receipt comes out of is part of working the desk.
 *
 * Per-gym settings are written into gyms.settings['pos']. The global `settings`
 * table cannot hold them: its `key` column is unique and has no gym_id, so on a
 * node with two gyms the second one would overwrite the first one's receipts.
 */
class PosSettingsController extends Controller
{
    use ReadsScalarQueryInput;
    use ResolvesPosContext;

    /** How far back the print queue looks. */
    private const PRINT_JOB_WINDOW_HOURS = 48;

    /** How many jobs a till takes at once. */
    private const PRINT_JOB_CLAIM_LIMIT = 10;

    /** A receipt or test page nobody has printed after this long is let go. */
    private const PRINT_JOB_WAIT_MINUTES = 10;

    /** A drawer must not open long after it was asked for, with nobody stood at the till. */
    private const DRAWER_KICK_WAIT_MINUTES = 2;

    /**
     * The till app keeps trying a job for about forty minutes before it gives
     * up, so a till that has said nothing for this long is not going to.
     */
    private const PRINT_JOB_SILENT_MINUTES = 60;

    public function __construct(private readonly PosSettingsPayload $payload)
    {
    }

    public function index(Request $request): View
    {
        return $this->page($request, 'index');
    }

    public function registers(Request $request): View
    {
        return $this->page($request, 'registers');
    }

    public function receipts(Request $request): View
    {
        return $this->page($request, 'receipts');
    }

    public function paymentMethods(Request $request): View
    {
        return $this->page($request, 'payment-methods');
    }

    public function printers(Request $request): View
    {
        return $this->page($request, 'printers');
    }

    /**
     * Add a till.
     */
    public function storeRegister(Request $request): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $data = $this->validateRegister($request, $gym, null);

        $register = new PosRegister();
        $register->gym_id = (int) $gym->id;
        $this->fillRegister($register, $gym, $data);
        $this->saveRegister($register, $data);

        return $this->posOk([
            'register' => ['id' => (int) $register->id, 'name' => (string) $register->name],
            'payload' => $this->payload->build($gym, $request->user(), 'registers'),
            'message' => 'Till added.',
        ], 201);
    }

    /**
     * Edit a till.
     */
    public function updateRegister(Request $request, int $register): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);
        $data = $this->validateRegister($request, $gym, $model);

        $this->fillRegister($model, $gym, $data);
        $this->saveRegister($model, $data);

        return $this->posOk([
            'register' => ['id' => (int) $model->id, 'name' => (string) $model->name],
            'payload' => $this->payload->build($gym, $request->user(), 'registers'),
            'message' => 'Till saved.',
        ]);
    }

    /**
     * Remove a till.
     *
     * A till that has taken money keeps its sales, so it is switched off rather
     * than removed — otherwise every one of those sales loses the desk it was
     * rung up on.
     */
    public function destroyRegister(Request $request, int $register): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if ($this->openShift($model) !== null) {
            return $this->posFail('That till still has a shift open. Close the day on it first.');
        }

        $hasSales = Transaction::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $model->id)
            ->exists();

        if ($hasSales) {
            return $this->posFail('That till has taken money, so it is kept for the sales it rang up. Switch it off instead.');
        }

        $model->delete();

        return $this->posOk([
            'payload' => $this->payload->build($gym, $request->user(), 'registers'),
            'message' => 'Till removed.',
        ]);
    }

    /**
     * Save what a receipt says.
     */
    public function updateReceipts(Request $request): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);

        $data = $request->validate([
            'print_company_details' => ['required', 'boolean'],
            'company_name' => ['nullable', 'string', 'max:120'],
            'company_address' => ['nullable', 'string', 'max:255'],
            'company_telephone' => ['nullable', 'string', 'max:40'],
            'vat_number' => ['nullable', 'string', 'max:40'],
            'footer_text' => ['nullable', 'string', 'max:300'],
            'print_logo' => ['required', 'boolean'],
            'paper_size' => ['required', Rule::in(PosSettingsPayload::PAPER_SIZES)],
            'show_tax' => ['required', 'boolean'],
            'remove_logo' => ['sometimes', 'boolean'],
            'logo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.PosSettingsPayload::LOGO_MAX_KILOBYTES],
        ], [
            'paper_size.in' => 'Choose 58mm or 80mm paper.',
            'logo.image' => 'That file is not a picture.',
            'logo.mimes' => 'Use a JPG, PNG or WEBP picture.',
            'logo.max' => 'That logo is too big. Every till carries a copy of it, so keep it under '
                .PosSettingsPayload::LOGO_MAX_KILOBYTES.'KB.',
        ]);

        $settings = $gym->settings ?? [];
        $logoPath = trim((string) data_get($settings, 'pos.receipt.logo_path', ''));

        if ($request->boolean('remove_logo') && $logoPath !== '' && ! str_contains($logoPath, '..')) {
            Storage::disk('local')->delete($logoPath);
            $logoPath = '';
        }

        if ($request->hasFile('logo')) {
            /** @var UploadedFile $file */
            $file = $request->file('logo');

            $next = 'gyms/'.(int) $gym->id.'/'.PosSettingsPayload::LOGO_DIRECTORY.'/'
                .Str::uuid()->toString().'.'.strtolower($file->getClientOriginalExtension() ?: 'png');

            Storage::disk('local')->put($next, $file->get());

            if ($logoPath !== '' && $logoPath !== $next && ! str_contains($logoPath, '..')) {
                Storage::disk('local')->delete($logoPath);
            }

            $logoPath = $next;
        }

        data_set($settings, 'pos.show_tax', (bool) $data['show_tax']);
        data_set($settings, 'pos.receipt', [
            'print_company_details' => (bool) $data['print_company_details'],
            'company_name' => trim((string) ($data['company_name'] ?? '')),
            'company_address' => trim((string) ($data['company_address'] ?? '')),
            'company_telephone' => trim((string) ($data['company_telephone'] ?? '')),
            'vat_number' => trim((string) ($data['vat_number'] ?? '')),
            'footer_text' => trim((string) ($data['footer_text'] ?? '')),
            'print_logo' => (bool) $data['print_logo'],
            'paper_size' => (string) $data['paper_size'],
            'logo_path' => $logoPath,
        ]);

        $gym->settings = $settings;
        $gym->save();

        return $this->posOk([
            'payload' => $this->payload->build($gym->refresh(), $request->user(), 'receipts'),
            'message' => 'Receipt setup saved.',
        ]);
    }

    /**
     * Save which tenders each till offers.
     *
     * Every till posts its whole row, and a missing key is read as "leave it
     * alone" rather than "switch it off" — an empty list is a real answer here
     * (the owner turned every tender off) and has to be told apart from a form
     * that never rendered the field.
     */
    public function updatePaymentMethods(Request $request): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);

        $data = $request->validate([
            'registers' => ['required', 'array', 'max:50'],
            'registers.*.id' => ['required', 'integer'],
            'registers.*.enabled_payment_methods' => ['present', 'nullable', 'array'],
            'registers.*.enabled_payment_methods.*' => [Rule::in(PosRegister::PAYMENT_METHODS)],
            'registers.*.cash_confirm_required' => ['sometimes', 'boolean'],
            'registers.*.tax_display' => ['sometimes', Rule::in([
                PosRegister::TAX_DISPLAY_INHERIT,
                PosRegister::TAX_DISPLAY_INCLUSIVE,
                PosRegister::TAX_DISPLAY_EXCLUSIVE,
            ])],
        ], [
            'registers.required' => 'There are no tills to save yet. Add one first.',
            'registers.*.enabled_payment_methods.*.in' => 'That is not a payment method a till can offer.',
        ]);

        // Every till is resolved before any of them is written, so a bad id in
        // the last row cannot leave the first few rows saved and the rest not.
        $resolved = [];
        foreach ($data['registers'] as $row) {
            $resolved[] = [$this->posRegister($request, (int) $row['id'], $gym), $row];
        }

        foreach ($resolved as [$register, $row]) {
            $settings = $register->settings ?? [];

            $methods = $row['enabled_payment_methods'] ?? null;
            $settings['enabled_payment_methods'] = is_array($methods)
                ? array_values(array_unique(array_map('strval', $methods)))
                : null;

            if (array_key_exists('cash_confirm_required', $row)) {
                $settings['cash_confirm_required'] = (bool) $row['cash_confirm_required'];
            }

            if (array_key_exists('tax_display', $row)) {
                $settings['tax_display'] = (string) $row['tax_display'];
            }

            $register->settings = $settings;
            $register->save();
        }

        return $this->posOk([
            'payload' => $this->payload->build($gym, $request->user(), 'payment-methods'),
            'message' => 'Payment methods saved.',
        ]);
    }

    /**
     * Add a printer.
     */
    public function storePrinter(Request $request): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $data = $this->validatePrinter($request);

        $printer = new PosPrinter();
        $printer->gym_id = (int) $gym->id;
        $this->fillPrinter($printer, $data);
        $printer->save();

        $this->settleDefaultPrinter($gym, $printer);

        return $this->posOk([
            'printer' => ['id' => (int) $printer->id, 'name' => (string) $printer->name],
            'payload' => $this->payload->build($gym, $request->user(), 'printers'),
            'message' => 'Printer added.',
        ], 201);
    }

    /**
     * Edit a printer.
     */
    public function updatePrinter(Request $request, int $printer): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $model = $this->findPrinter($gym, $printer);
        $data = $this->validatePrinter($request);

        $this->fillPrinter($model, $data);
        $model->save();

        $this->settleDefaultPrinter($gym, $model);

        return $this->posOk([
            'printer' => ['id' => (int) $model->id, 'name' => (string) $model->name],
            'payload' => $this->payload->build($gym, $request->user(), 'printers'),
            'message' => 'Printer saved.',
        ]);
    }

    /**
     * Remove a printer.
     */
    public function destroyPrinter(Request $request, int $printer): JsonResponse
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);
        $model = $this->findPrinter($gym, $printer);

        $stillWaiting = $this->forgetPrinter($gym, $model);
        if ($stillWaiting !== null) {
            return $this->posFail($stillWaiting);
        }

        return $this->posOk([
            'payload' => $this->payload->build($gym, $request->user(), 'printers'),
            'message' => 'Printer removed.',
        ]);
    }

    /**
     * Take a printer off the gym, unless receipts are still waiting for it.
     * Returns what to tell the person when they are, else null once it is gone.
     */
    private function forgetPrinter(Gym $gym, PosPrinter $model): ?string
    {
        $queued = PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('pos_printer_id', (int) $model->id)
            ->whereIn('status', [PosPrintJob::STATUS_QUEUED, PosPrintJob::STATUS_PRINTING])
            ->count();

        if ($queued > 0) {
            return 'That printer still has '.$queued.' receipt'.($queued === 1 ? '' : 's')
                .' waiting. Print or cancel them first.';
        }

        // Any till pointed at it has to be let go of, or it keeps sending
        // receipts to a printer that is not there any more.
        $this->clearPrinterFromRegisters($gym, (int) $model->id);

        $model->delete();

        return null;
    }

    // The till's own printer handling. These are worked by the cashier, so they
    // need to be allowed on the till rather than to hold the settings
    // permission.

    /**
     * Save a printer the till found, and point this till at it.
     */
    public function registerPrinter(Request $request, int $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:120'],
            'purpose' => ['sometimes', 'string', 'max:32'],
            'connection_type' => ['sometimes', Rule::in(PosPrinter::CONNECTION_TYPES)],
            'paper_size' => ['sometimes', Rule::in(PosSettingsPayload::PAPER_SIZES)],
            'select' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Give the printer a name.',
            'connection_type.in' => 'That is not a connection this till knows how to use.',
        ]);

        $name = trim((string) $data['name']);
        $address = trim((string) ($data['address'] ?? ''));

        // A till that is set up twice would otherwise leave two rows with the
        // same name, and the cashier could not tell them apart.
        $printer = PosPrinter::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('name', $name)
            ->when($address !== '', static fn ($query) => $query->where('address', $address))
            ->first();

        if (! $printer instanceof PosPrinter) {
            $printer = new PosPrinter();
            $printer->gym_id = (int) $gym->id;
        }

        $printer->name = $name;
        $printer->purpose = PosPrinter::PURPOSE_RECEIPT;
        $printer->connection_type = (string) ($data['connection_type'] ?? 'network');
        $printer->address = $address === '' ? null : $address;
        $printer->paper_size = (string) ($data['paper_size'] ?? $printer->paper_size ?? '80mm');
        $printer->is_active = true;
        $printer->save();

        if (($data['select'] ?? true) !== false) {
            $this->assignPrinterToRegister($model, (int) $printer->id);
        }

        return $this->posOk([
            'printer' => $this->printerResponse($printer),
            'message' => 'Printer saved.',
        ], 201);
    }

    /**
     * Take a printer off the till's list, from the Device hub. The same as
     * removing it in settings, but allowed to anyone working the till.
     */
    public function unregisterPrinter(Request $request, int $register, int $printer): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $stillWaiting = $this->forgetPrinter($gym, $this->findPrinter($gym, $printer));
        if ($stillWaiting !== null) {
            return $this->posFail($stillWaiting);
        }

        return $this->posOk(['message' => 'Printer removed.']);
    }

    /**
     * Point this till at a printer, or at none.
     */
    public function selectPrinter(Request $request, int $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $data = $request->validate([
            'printer_id' => ['present', 'nullable', 'integer'],
        ]);

        $printerId = (int) ($data['printer_id'] ?? 0);

        if ($printerId <= 0) {
            $this->assignPrinterToRegister($model, null);

            return $this->posOk(['message' => 'This till is not printing receipts.']);
        }

        $printer = $this->findPrinter($gym, $printerId);

        if (! $printer->is_active) {
            return $this->posFail('That printer is switched off in settings. Switch it on first.');
        }

        $this->assignPrinterToRegister($model, (int) $printer->id);

        return $this->posOk([
            'printer' => $this->printerResponse($printer),
            'message' => 'Receipts now print to '.$printer->name.'.',
        ]);
    }

    /**
     * Send a test page.
     */
    public function testPrinter(Request $request, int $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $data = $request->validate([
            'printer_id' => ['present', 'nullable', 'integer'],
        ]);

        $printerId = (int) ($data['printer_id'] ?? 0);
        $printer = $printerId > 0 ? $this->findPrinter($gym, $printerId) : null;

        if ($printer === null) {
            $assigned = $model->receiptPrinterId();
            $printer = $assigned === null ? null : $this->findPrinter($gym, $assigned);
        }

        if ($printer === null) {
            return $this->posFail('Pick a printer first — this till is not set to print to one.');
        }

        $job = new PosPrintJob();
        $job->gym_id = (int) $gym->id;
        $job->pos_printer_id = (int) $printer->id;
        $job->created_by_user_id = (int) $request->user()->id;
        $job->status = PosPrintJob::STATUS_QUEUED;
        $job->attempts = 0;
        // A deliberate test is never a duplicate, so it gets its own reference.
        $job->client_ref = 'test-'.Str::uuid()->toString();
        $job->payload = [
            'job_type' => 'test',
            'paper' => $printer->isNarrowPaper() ? 58 : 80,
            'register' => ['id' => (int) $model->id, 'name' => (string) $model->name],
            'lines' => [
                (string) $gym->name,
                'Test page',
                'Till: '.$model->name.' ('.$model->code.')',
                'Printed '.Carbon::now()->format('j M Y, H:i'),
            ],
        ];
        $job->save();

        return $this->posOk([
            'job' => ['id' => (int) $job->id],
            'message' => 'Test page queued for '.$printer->name.'.',
        ], 201);
    }

    /**
     * What is waiting to come out of a printer.
     */
    public function printJobs(Request $request, int $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $status = $this->scalarInput($request, 'status');
        $since = Carbon::now()->subHours(self::PRINT_JOB_WINDOW_HOURS);

        $base = static fn () => PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('created_at', '>=', $since);

        $counts = [
            'queued' => $base()->where('status', PosPrintJob::STATUS_QUEUED)->count(),
            'printing' => $base()->where('status', PosPrintJob::STATUS_PRINTING)->count(),
            'printed' => $base()->where('status', PosPrintJob::STATUS_PRINTED)->count(),
            'failed' => $base()->where('status', PosPrintJob::STATUS_FAILED)->count(),
            'cancelled' => $base()->where('status', PosPrintJob::STATUS_CANCELLED)->count(),
        ];

        // "Pending" on the till means anything that has not come out yet.
        $counts['pending'] = $counts['queued'] + $counts['printing'];

        $query = $base()->with('printer:id,name')->orderByDesc('id')->limit(100);

        if ($status === 'pending') {
            $query->whereIn('status', [PosPrintJob::STATUS_QUEUED, PosPrintJob::STATUS_PRINTING]);
        } elseif (in_array($status, PosPrintJob::STATUSES, true)) {
            $query->where('status', $status);
        }

        $jobs = $query->get()->map(fn (PosPrintJob $job): array => [
            'id' => (int) $job->id,
            'job_type' => $this->printJobType($job),
            'printer_name' => (string) ($job->printer?->name ?? ''),
            'sale_id' => $job->transaction_id === null ? null : (int) $job->transaction_id,
            'status' => (string) $job->status,
            'attempts' => (int) $job->attempts,
            'error' => (string) ($job->error ?? ''),
            'queued_at' => optional($job->created_at)->toIso8601String(),
        ])->values()->all();

        return $this->posOk(['jobs' => $jobs, 'counts' => $counts]);
    }

    /**
     * Send a failed job back to the printer.
     */
    public function retryPrintJob(Request $request, int $register, int $job): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $printJob = PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->find($job);

        if (! $printJob instanceof PosPrintJob) {
            return $this->posFail('That print job is no longer here.', 404);
        }

        if (in_array($printJob->status, [PosPrintJob::STATUS_QUEUED, PosPrintJob::STATUS_PRINTING], true)) {
            return $this->posOk(['message' => 'That one is already on its way to the printer.']);
        }

        if ($printJob->status === PosPrintJob::STATUS_PRINTED) {
            return $this->posFail('That receipt already printed. Use Reprint on the sale if you need another copy.');
        }

        if ((int) $printJob->attempts >= PosPrintJob::MAX_ATTEMPTS) {
            return $this->posFail('This has been tried '.PosPrintJob::MAX_ATTEMPTS
                .' times already. Check the printer is on and has paper, then print the receipt again from the sale.');
        }

        $printJob->status = PosPrintJob::STATUS_QUEUED;
        $printJob->error = null;
        $printJob->save();

        return $this->posOk(['message' => 'Sent back to the printer.']);
    }

    /**
     * Hand this till the jobs waiting for its printer.
     *
     * The till app prints, but it is the till page that is signed in, so the
     * page asks for the jobs and passes them on. Each job goes to one till
     * only: it is moved from queued to printing in a single update that only
     * one caller can win, and two tills sharing a printer never both get it.
     */
    public function claimPrintJobs(Request $request, int $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $snapshot = app(PosSnapshotService::class);
        $printer = $snapshot->receiptPrinter($gym, $model);

        if (! $printer instanceof PosPrinter) {
            return $this->posOk([
                'printer' => null,
                'jobs' => [],
                'print_jobs' => $this->printJobCounts($gym),
            ]);
        }

        $this->letGoOfStalePrintJobs($gym, $printer);

        $waiting = $this->printJobsFor($gym, $printer)
            ->where('status', PosPrintJob::STATUS_QUEUED)
            ->where('attempts', '<', PosPrintJob::MAX_ATTEMPTS)
            ->orderBy('id')
            ->limit(self::PRINT_JOB_CLAIM_LIMIT)
            ->pluck('id');

        $taken = [];

        foreach ($waiting as $id) {
            $won = PosPrintJob::query()
                ->withoutGlobalScope('gym')
                ->whereKey($id)
                ->where('status', PosPrintJob::STATUS_QUEUED)
                ->update([
                    'status' => PosPrintJob::STATUS_PRINTING,
                    'attempts' => DB::raw('attempts + 1'),
                    'error' => null,
                ]);

            if ($won === 1) {
                $taken[] = (int) $id;
            }
        }

        $jobs = $taken === [] ? [] : PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->whereIn('id', $taken)
            ->orderBy('id')
            ->get()
            ->map(fn (PosPrintJob $job): array => [
                'id' => (int) $job->id,
                'type' => $this->printJobType($job),
                // Which try this is. The till sends it back with the result,
                // so a late answer about an earlier try changes nothing.
                'attempt' => (int) $job->attempts,
                'payload' => (array) ($job->payload ?? []),
            ])
            ->all();

        return $this->posOk([
            'printer' => $snapshot->printTarget($printer),
            'jobs' => $jobs,
            'print_jobs' => $this->printJobCounts($gym),
        ]);
    }

    /**
     * The till says how a job it took went.
     */
    public function reportPrintJobResult(Request $request, int $register, int $job): JsonResponse
    {
        $gym = $this->currentGym($request);
        $model = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($request->user(), $model)) {
            return $this->posFail('You are not set up to work on that till.', 403);
        }

        $data = $request->validate([
            'status' => ['required', Rule::in([PosPrintJob::STATUS_PRINTED, PosPrintJob::STATUS_FAILED])],
            'attempt' => ['sometimes', 'integer', 'min:1'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $printJob = PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->find($job);

        if (! $printJob instanceof PosPrintJob) {
            return $this->posFail('That print job is no longer here.', 404);
        }

        $printed = $data['status'] === PosPrintJob::STATUS_PRINTED;
        $error = trim((string) ($data['error'] ?? ''));

        // Only a job that is out with a till has an answer to give, and only
        // for the try it is on now. Anything else is an old answer arriving
        // late, after the job was sent back to the printer or given up on.
        $changed = PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->whereKey((int) $printJob->id)
            ->where('status', PosPrintJob::STATUS_PRINTING)
            ->when(isset($data['attempt']), static fn ($query) => $query->where('attempts', (int) $data['attempt']))
            ->update([
                'status' => $printed ? PosPrintJob::STATUS_PRINTED : PosPrintJob::STATUS_FAILED,
                'error' => $printed ? null : ($error !== '' ? $error : 'The printer did not print this.'),
            ]);

        $printJob->refresh();

        return $this->posOk([
            'changed' => $changed === 1,
            'job' => [
                'id' => (int) $printJob->id,
                'status' => (string) $printJob->status,
                'attempts' => (int) $printJob->attempts,
                'can_retry' => $printJob->canRetry(),
            ],
            'print_jobs' => $this->printJobCounts($gym),
        ]);
    }

    // Internals.

    /**
     * The jobs that come out of this printer.
     *
     * A receipt queued from a till with no printer picked carries no printer
     * of its own. It belongs to the gym's default printer, which is where that
     * till prints.
     */
    private function printJobsFor(Gym $gym, PosPrinter $printer): Builder
    {
        return PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where(static function ($query) use ($printer): void {
                $query->where('pos_printer_id', (int) $printer->id);

                if ($printer->is_default) {
                    $query->orWhereNull('pos_printer_id');
                }
            });
    }

    /**
     * Stop jobs for this printer that nobody is going to print.
     *
     * Without this the first till to ask would print every receipt left over
     * from days ago and open the drawer for each old request. A job a till
     * took and never answered for is closed too, so it stops counting as on
     * its way. Both can be sent back to the printer from the print queue.
     */
    private function letGoOfStalePrintJobs(Gym $gym, PosPrinter $printer): void
    {
        $this->printJobsFor($gym, $printer)
            ->where('status', PosPrintJob::STATUS_QUEUED)
            ->where('payload->kind', 'cash_drawer_kick')
            ->where('updated_at', '<', Carbon::now()->subMinutes(self::DRAWER_KICK_WAIT_MINUTES))
            ->update([
                'status' => PosPrintJob::STATUS_CANCELLED,
                'error' => 'The drawer was not opened in time. Open it again if you still need to.',
            ]);

        $this->printJobsFor($gym, $printer)
            ->where('status', PosPrintJob::STATUS_QUEUED)
            ->where('updated_at', '<', Carbon::now()->subMinutes(self::PRINT_JOB_WAIT_MINUTES))
            ->update([
                'status' => PosPrintJob::STATUS_CANCELLED,
                'error' => 'This was not printed in time. Print it again if you still need it.',
            ]);

        $this->printJobsFor($gym, $printer)
            ->where('status', PosPrintJob::STATUS_PRINTING)
            ->where('updated_at', '<', Carbon::now()->subMinutes(self::PRINT_JOB_SILENT_MINUTES))
            ->update([
                'status' => PosPrintJob::STATUS_FAILED,
                'error' => 'The till did not say whether this printed. Check the printer, then print it again if you need it.',
            ]);
    }

    /**
     * What a job is, whichever of the three places queued it.
     */
    private function printJobType(PosPrintJob $job): string
    {
        $payload = (array) ($job->payload ?? []);

        if (($payload['kind'] ?? null) === 'cash_drawer_kick') {
            return 'cash_drawer_kick';
        }

        return ($payload['job_type'] ?? null) === 'test' ? 'test' : 'receipt';
    }

    /**
     * The counts behind the till's print badge, as the 45-second poll gives them.
     *
     * @return array{failed: int, pending: int}
     */
    private function printJobCounts(Gym $gym): array
    {
        $counts = PosPrintJob::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereIn('status', [
                PosPrintJob::STATUS_FAILED,
                PosPrintJob::STATUS_QUEUED,
                PosPrintJob::STATUS_PRINTING,
            ])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'failed' => (int) ($counts[PosPrintJob::STATUS_FAILED] ?? 0),
            'pending' => (int) ($counts[PosPrintJob::STATUS_QUEUED] ?? 0)
                + (int) ($counts[PosPrintJob::STATUS_PRINTING] ?? 0),
        ];
    }

    private function page(Request $request, string $section): View
    {
        Gate::authorize('manage-settings');

        $gym = $this->currentGym($request);

        $posSettingsPayload = $this->payload->build($gym, $request->user(), $section);

        return view('pos.settings.page', compact('posSettingsPayload'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRegister(Request $request, Gym $gym, ?PosRegister $register): array
    {
        $gymId = (int) $gym->id;

        return $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'code' => [
                'required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/',
                function (string $attribute, mixed $value, callable $fail) use ($gymId, $register): void {
                    if (! is_string($value)) {
                        return; // the 'string' rule has already refused it
                    }

                    $clash = PosRegister::query()
                        ->withoutGlobalScope('gym')
                        ->where('gym_id', $gymId)
                        ->where('code', strtoupper(trim((string) $value)))
                        ->when($register !== null, static fn ($query) => $query->where('id', '!=', $register->id))
                        ->exists();

                    if ($clash) {
                        $fail('Another till already uses that code. Every till needs its own.');
                    }
                },
            ],
            'is_active' => ['sometimes', 'boolean'],
            'default_float' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'stripe_terminal_reader_id' => [
                'present', 'nullable', 'integer',
                Rule::exists('stripe_terminal_readers', 'id')->where('gym_id', $gymId)->whereNull('archived_at'),
            ],
            'receipt_printer_id' => [
                'present', 'nullable', 'integer',
                Rule::exists('pos_printers', 'id')->where('gym_id', $gymId),
            ],
            'enabled_payment_methods' => ['present', 'nullable', 'array'],
            'enabled_payment_methods.*' => [Rule::in(PosRegister::PAYMENT_METHODS)],
            'cash_confirm_required' => ['sometimes', 'boolean'],
            'tax_display' => ['sometimes', Rule::in([
                PosRegister::TAX_DISPLAY_INHERIT,
                PosRegister::TAX_DISPLAY_INCLUSIVE,
                PosRegister::TAX_DISPLAY_EXCLUSIVE,
            ])],
            'staff' => ['sometimes', 'array', 'max:200'],
            'staff.*' => ['array'],
            'staff.*.user_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('users', 'id')
                    ->where('gym_id', $gymId)
                    ->whereIn('role', PosRegisterUser::ASSIGNABLE_ROLES)
                    ->whereNull('deleted_at'),
            ],
            'staff.*.can_discount' => ['sometimes', 'boolean'],
            'staff.*.can_refund' => ['sometimes', 'boolean'],
        ], [
            'staff.*.user_id.*' => 'Only front desk accounts at this gym can be added to a till.',
            'name.required' => 'Give the till a name, like "Front desk".',
            'code.required' => 'Give the till a short code. It is what shows on reports.',
            'code.regex' => 'Use letters, numbers, spaces, dashes or underscores in the code.',
            'default_float.numeric' => 'Enter the float as a number, like 100.',
            'stripe_terminal_reader_id.exists' => 'Pick a card reader this gym has registered.',
            'receipt_printer_id.exists' => 'Pick a printer this gym has set up.',
            'enabled_payment_methods.*.in' => 'That is not a payment method a till can offer.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillRegister(PosRegister $register, Gym $gym, array $data): void
    {
        $register->name = trim((string) $data['name']);
        $register->code = strtoupper(trim((string) $data['code']));
        $register->is_active = (bool) ($data['is_active'] ?? true);
        $register->default_float = (float) ($data['default_float'] ?? 0);
        $register->stripe_terminal_reader_id = $this->idOrNull($data['stripe_terminal_reader_id'] ?? null);

        $settings = $register->settings ?? [];

        $methods = $data['enabled_payment_methods'] ?? null;
        $settings['enabled_payment_methods'] = is_array($methods)
            ? array_values(array_unique(array_map('strval', $methods)))
            : null;

        if (array_key_exists('cash_confirm_required', $data)) {
            $settings['cash_confirm_required'] = (bool) $data['cash_confirm_required'];
        }

        if (array_key_exists('tax_display', $data)) {
            $settings['tax_display'] = (string) $data['tax_display'];
        }

        $settings['receipt_printer_id'] = $this->idOrNull($data['receipt_printer_id'] ?? null);

        $register->settings = $settings;
    }

    /**
     * Save the till and, when the form sent one, its staff list.
     *
     * A missing `staff` key is read as "leave it alone"; an empty list is a
     * real answer and takes everybody off the till.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveRegister(PosRegister $register, array $data): void
    {
        DB::transaction(function () use ($register, $data): void {
            $register->save();

            if (! array_key_exists('staff', $data)) {
                return;
            }

            $keep = [];

            foreach ($data['staff'] as $row) {
                $keep[] = (int) $row['user_id'];

                PosRegisterUser::query()->withoutGlobalScopes()->updateOrCreate(
                    ['pos_register_id' => (int) $register->id, 'user_id' => (int) $row['user_id']],
                    [
                        'gym_id' => (int) $register->gym_id,
                        'can_discount' => (bool) ($row['can_discount'] ?? false),
                        'can_refund' => (bool) ($row['can_refund'] ?? false),
                    ]
                );
            }

            PosRegisterUser::query()
                ->withoutGlobalScopes()
                ->where('pos_register_id', (int) $register->id)
                ->whereNotIn('user_id', $keep)
                ->delete();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePrinter(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'connection_type' => ['required', Rule::in(PosPrinter::CONNECTION_TYPES)],
            'address' => ['nullable', 'string', 'max:120', 'required_if:connection_type,network'],
            'paper_size' => ['required', Rule::in(PosSettingsPayload::PAPER_SIZES)],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'name.required' => 'Give the printer a name, like "Front desk".',
            'connection_type.required' => 'Say how the printer is connected.',
            'connection_type.in' => 'That is not a connection a till knows how to use.',
            'address.required_if' => 'A network printer needs its IP address, like 192.168.0.50.',
            'paper_size.in' => 'Choose 58mm or 80mm paper.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillPrinter(PosPrinter $printer, array $data): void
    {
        $address = trim((string) ($data['address'] ?? ''));

        $printer->name = trim((string) $data['name']);
        $printer->purpose = PosPrinter::PURPOSE_RECEIPT;
        $printer->connection_type = (string) $data['connection_type'];
        $printer->address = $address === '' ? null : $address;
        $printer->paper_size = (string) $data['paper_size'];
        $printer->is_default = (bool) ($data['is_default'] ?? false);
        $printer->is_active = (bool) ($data['is_active'] ?? true);
    }

    /**
     * Only one printer can be the gym's default.
     */
    private function settleDefaultPrinter(Gym $gym, PosPrinter $printer): void
    {
        if (! $printer->is_default) {
            return;
        }

        PosPrinter::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('id', '!=', (int) $printer->id)
            ->where('is_default', true)
            ->update(['is_default' => false]);
    }

    private function clearPrinterFromRegisters(Gym $gym, int $printerId): void
    {
        $registers = PosRegister::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->get();

        foreach ($registers as $register) {
            if ($register->receiptPrinterId() !== $printerId) {
                continue;
            }

            $this->assignPrinterToRegister($register, null);
        }
    }

    private function assignPrinterToRegister(PosRegister $register, ?int $printerId): void
    {
        $settings = $register->settings ?? [];
        $settings['receipt_printer_id'] = $printerId;
        $register->settings = $settings;
        $register->save();
    }

    private function findPrinter(Gym $gym, int $printerId): PosPrinter
    {
        $printer = PosPrinter::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->find($printerId);

        if (! $printer instanceof PosPrinter) {
            abort(404);
        }

        return $printer;
    }

    /**
     * @return array<string, mixed>
     */
    private function printerResponse(PosPrinter $printer): array
    {
        return [
            'id' => (int) $printer->id,
            'name' => (string) $printer->name,
            'purpose' => (string) $printer->purpose,
            'connection_type' => (string) $printer->connection_type,
            'address' => (string) ($printer->address ?? ''),
            'paper_size' => (string) ($printer->paper_size ?: '80mm'),
            'active' => (bool) $printer->is_active,
        ];
    }

    private function idOrNull(mixed $value): ?int
    {
        $id = (int) ($value ?? 0);

        return $id > 0 ? $id : null;
    }

}

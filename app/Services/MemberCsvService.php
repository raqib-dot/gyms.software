<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\User;
use App\Models\MembershipPlan;
use App\Support\CsvCell;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MemberCsvService
{
    public const REQUEST_ON_NEXT_SIGNON_TOKEN = 'request@on.next.signon';
    public const CSV_DATE_FORMAT = 'd-m-Y';
    public const CSV_DATE_FORMAT_SLASH = 'd/m/Y';
    /** Used only when the caller does not pass the member form's message (see MemberController::memberLimitMessage). */
    public const MEMBER_LIMIT_MESSAGE = 'This gym has reached its package member limit. Please upgrade your plan.';
    public const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * Columns we export and include in the import template.
     *
     * Notes:
     * - We match members by `email` if provided, otherwise by `member_number`.
     * - `first_name` and `surname` (or `last_name`) are required for import.
     * - `pin_code` is optional; if omitted we generate one.
     */
    public const CSV_HEADERS = [
        'member_number',
        'email',
        'first_name',
        'surname',
        'date_of_birth',
        'registration_date',
        'membership_start_date',
        'membership_end_date',
        'membership_plan_id',
        'membership_plan_name',
        'photo_path',
        'phone_number',
        'fingerprint_data',
        'house_number',
        'address',
        'city',
        'postcode',
        'is_active',
        'pin_code',
    ];

    /**
     * PINs already held by members of the gym being imported into: PIN =>
     * the ids of the members holding it. Read once per import (see
     * loadPinBook) instead of decrypting every member's PIN again for every
     * row.
     *
     * @var array<string,array<int,int>>|null
     */
    private ?array $pinOwners = null;

    /** @var array<int,string> member id => PIN, the other way round. */
    private array $pinByMember = [];

    /** @var array<int,string> member id => bcrypt hash of a PIN stored the old one-way way. */
    private array $hashedPins = [];

    /**
     * @param  array<int, int>  $memberIds  Narrows the export to a selection; empty means the whole gym.
     * @return callable():void
     */
    public function exportMembersCallback(int $gymId, array $memberIds = []): callable
    {
        return function () use ($gymId, $memberIds) {
            $file = fopen('php://output', 'w');
            if ($file === false) {
                return;
            }

            // Without the byte order mark Excel reads the file as Windows-1252
            // and shows "José" as "JosÃ©". The import skips it.
            fwrite($file, self::UTF8_BOM);
            fputcsv($file, self::CSV_HEADERS);

            User::query()
                ->where('gym_id', $gymId)
                ->where('role', 'member')
                ->when($memberIds !== [], fn ($query) => $query->whereIn('id', $memberIds))
                ->with(['activeMembership.membershipPlan'])
                ->orderBy('id')
                ->chunk(200, function ($members) use ($file) {
                    foreach ($members as $member) {
                        [$houseNumber, $address] = $this->splitAddressLine1($member->address_line_1);
                        $activeMembership = $member->activeMembership;

                        // Members type their own names, phone and address, so
                        // those cells are neutralised before a spreadsheet can
                        // run them as formulas. The fingerprint template stays
                        // raw: it is machine data (base64 can start with "+")
                        // and must import back byte for byte.
                        fputcsv($file, [
                            CsvCell::safe($member->member_number),
                            CsvCell::safe($member->email),
                            CsvCell::safe($member->first_name),
                            CsvCell::safe($member->last_name),
                            $member->date_of_birth?->format(self::CSV_DATE_FORMAT),
                            $member->created_at?->format(self::CSV_DATE_FORMAT),
                            $activeMembership?->start_date?->format(self::CSV_DATE_FORMAT),
                            $activeMembership?->end_date?->format(self::CSV_DATE_FORMAT),
                            $activeMembership?->membership_plan_id,
                            CsvCell::safe($activeMembership?->membershipPlan?->name),
                            CsvCell::safe($member->photo_path),
                            CsvCell::safe($member->phone),
                            $member->biometric_template,
                            CsvCell::safe($houseNumber),
                            CsvCell::safe($address),
                            CsvCell::safe($member->city),
                            CsvCell::safe($member->postcode),
                            $member->is_active ? '1' : '0',
                            '', // never export PIN (only allow importing it)
                        ]);
                    }
                });

            fclose($file);
        };
    }

    /**
     * Example row (safe placeholder data), aligned with CSV_HEADERS.
     *
     * @return array<int, string>
     */
    public function exampleRow(): array
    {
        return [
            'MEM240101ABCD',
            'jane.doe@example.com',
            'Jane',
            'Doe',
            '15-01-1990',
            now()->subDays(10)->format(self::CSV_DATE_FORMAT),
            now()->startOfMonth()->format(self::CSV_DATE_FORMAT),
            now()->addMonth()->startOfMonth()->subDay()->format(self::CSV_DATE_FORMAT),
            '1',
            'Standard',
            'member-photos/1/photo_example.jpg',
            '+44 7700 900123',
            '',
            '1',
            'High Street',
            'London',
            'SW1A 1AA',
            '1',
            '12345',
        ];
    }

    /**
     * @return callable():void
     */
    public function importTemplateCallback(): callable
    {
        return function () {
            $file = fopen('php://output', 'w');
            if ($file === false) {
                return;
            }

            fwrite($file, self::UTF8_BOM);
            fputcsv($file, self::CSV_HEADERS);
            fputcsv($file, $this->exampleRow());

            fclose($file);
        };
    }

    /**
     * @param  int|null  $newMemberSlots  How many more members the gym's package lets it have
     *                                    (new or restored); null means no limit.
     * @param  string|null  $memberLimitMessage  What a row past that limit fails with. The
     *                                           member form shows the same words.
     * @param  int  $startAt  The first row to import, counted from 0 (the row after the
     *                        headers). The import page sends a big file in several turns
     *                        and passes back the next_start of the turn before.
     * @param  float|null  $secondsToSpend  Stop between rows once this long has passed and
     *                                      say where to carry on; null imports every row.
     * @return array{created:int,updated:int,restored:int,failed:int,errors:array<int,array{row:int,error:string}>,new_pins:array<int,int>,total_rows:int,next_start:int|null}
     *                                           new_pins lists the rows of restored members who were given a new PIN.
     *                                           next_start is null once the last row is done.
     */
    public function importMembers(
        int $gymId,
        UploadedFile $csvFile,
        ?int $newMemberSlots = null,
        ?string $memberLimitMessage = null,
        int $startAt = 0,
        ?float $secondsToSpend = null,
    ): array {
        $startedAt = microtime(true);
        $memberLimitMessage ??= self::MEMBER_LIMIT_MESSAGE;

        $rows = $this->parseCsvFile($csvFile);
        $totalRows = count($rows);
        $startAt = max(0, $startAt);

        $this->pinOwners = null;
        $this->pinByMember = [];
        $this->hashedPins = [];

        // Worked out from the whole file, which is read again every turn, so
        // a later turn still knows the emails an earlier turn's rows used.
        $sharedEmailRows = $this->rowsSharingAnEarlierRowsEmail($rows);

        $results = [
            'created' => 0,
            'updated' => 0,
            'restored' => 0,
            'failed' => 0,
            'errors' => [],
            'new_pins' => [],
            'total_rows' => $totalRows,
            'next_start' => null,
        ];

        for ($i = $startAt; $i < $totalRows; $i++) {
            // A file of a few thousand members takes minutes, and the web
            // server and Cloudflare cut a request off after about a minute:
            // staff saw an error while the import carried on out of sight.
            // Stopping between rows, never inside one, lets the page send
            // the rest in another turn. At least one row is done each turn,
            // so a slow row cannot stall the import.
            if ($secondsToSpend !== null && $i > $startAt && (microtime(true) - $startedAt) >= $secondsToSpend) {
                $results['next_start'] = $i;
                break;
            }

            $row = $rows[$i];

            // +2 because CSV is 1-indexed and row 1 is headers
            $rowNumber = $i + 2;

            try {
                $email = $this->nullify($row['email'] ?? null);
                $memberNumber = $this->nullify($row['member_number'] ?? null);
                $firstName = $this->nullify($row['first_name'] ?? null);
                $lastName = $this->nullify($row['surname'] ?? ($row['last_name'] ?? null));

                $registrationDate = $this->parseDateOrNull($row['registration_date'] ?? null, 'registration_date');
                $membershipStartDate = $this->parseDateOrNull($row['membership_start_date'] ?? null, 'membership_start_date');
                $membershipEndDate = $this->parseDateOrNull($row['membership_end_date'] ?? null, 'membership_end_date');

                $membershipPlan = $this->resolveMembershipPlan($gymId, $row);

                $photoPath = $this->nullify($row['photo_path'] ?? null);
                $phone = $this->nullify($row['phone_number'] ?? ($row['phone'] ?? null));

                $houseNumber = $this->nullify($row['house_number'] ?? null);
                $address = $this->nullify($row['address'] ?? null);
                $addressLine1 = $this->nullify($row['address_line_1'] ?? null);

                $fingerprintData = $this->nullify($row['fingerprint_data'] ?? ($row['biometric_template'] ?? ($row['fingerprint_template'] ?? null)));
                if ($fingerprintData !== null && strlen(trim($fingerprintData)) < 100) {
                    throw new \InvalidArgumentException('fingerprint_data must be at least 100 characters');
                }

                if ($firstName === null || $lastName === null) {
                    throw new \InvalidArgumentException('Missing required fields: first_name, surname');
                }

                $emailIsPlaceholder = false;
                if ($email !== null) {
                    $email = strtolower(trim($email));

                    // Our export writes this placeholder for members who never
                    // gave an email. It is not an address: read it as blank so
                    // the row is matched by member_number. Matched by email,
                    // every such row landed on the same member and overwrote
                    // them one after another.
                    if ($email === self::REQUEST_ON_NEXT_SIGNON_TOKEN) {
                        $email = null;
                        $emailIsPlaceholder = true;
                    } elseif (Validator::make(['email' => $email], ['email' => ['email', 'max:255']])->fails()) {
                        // Words like "none" or "n/a" would be shared by many
                        // rows and merge them into one member the same way.
                        // Same check as the member form.
                        throw new \InvalidArgumentException('email is not a valid email address. Fix it, or leave it blank');
                    }
                }

                $identifier = $email ?? $memberNumber;
                if ($identifier === null) {
                    throw new \InvalidArgumentException('Missing required identifier: email or member_number');
                }

                // A row is matched by its email, so the second of two people
                // on one address (a parent and child) was written over the
                // first: one member left, with the second person's name, PIN
                // and fingerprint, and the results called it an update.
                if (isset($sharedEmailRows[$i])) {
                    throw new \InvalidArgumentException("email is the same as row {$sharedEmailRows[$i]}, which has a different name. If both rows are the same member, make the names match. If they are two people, give this one their own email, or leave email blank and fill in member_number");
                }

                $combinedAddressLine1 = null;
                if ($houseNumber !== null || $address !== null) {
                    $combinedAddressLine1 = trim(trim((string) ($houseNumber ?? '')) . ' ' . trim((string) ($address ?? '')));
                    $combinedAddressLine1 = $combinedAddressLine1 === '' ? null : $combinedAddressLine1;
                }

                if ($combinedAddressLine1 === null) {
                    $combinedAddressLine1 = $addressLine1;
                }

                $attributes = [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'name' => trim($firstName . ' ' . $lastName),
                ];

                if ($phone !== null) {
                    $attributes['phone'] = $phone;
                }

                $dateOfBirth = $this->parseDateOrNull($row['date_of_birth'] ?? null, 'date_of_birth');
                if ($dateOfBirth !== null) {
                    $attributes['date_of_birth'] = $dateOfBirth;
                }

                if ($photoPath !== null) {
                    $attributes['photo_path'] = $photoPath;
                }

                if ($combinedAddressLine1 !== null) {
                    $attributes['address_line_1'] = $combinedAddressLine1;
                }

                $city = $this->nullify($row['city'] ?? null);
                if ($city !== null) {
                    $attributes['city'] = $city;
                }

                $postcode = $this->nullify($row['postcode'] ?? null);
                if ($postcode !== null) {
                    $attributes['postcode'] = $postcode;
                }

                // The template always has an is_active column, so a blank cell
                // means "not given": an existing member keeps what they have and
                // a new one starts active. Read as "no", it switched members off
                // and the kiosk turned them away.
                $isActive = $this->parseActiveFlag($row['is_active'] ?? null);
                if ($isActive !== null) {
                    $attributes['is_active'] = $isActive;
                }

                $pin = $this->nullify($row['pin_code'] ?? null);
                if ($pin !== null) {
                    $pin = trim($pin);
                    if (!preg_match('/^[0-9]{5}$/', $pin)) {
                        throw new \InvalidArgumentException('pin_code must be exactly 5 digits');
                    }
                }

                $existing = $this->findExistingMember($gymId, $email, $memberNumber);

                // Only our export writes the placeholder, and it lists members
                // the gym already has. When the number is not found (Excel
                // drops leading zeros, say) this is not a new person: made
                // new, they would be a second copy of a member, with a PIN
                // and membership of their own.
                if (! $existing && $emailIsPlaceholder) {
                    throw new \InvalidArgumentException('member_number '.$memberNumber.' was not found. A row with the email '.self::REQUEST_ON_NEXT_SIGNON_TOKEN.' must keep the member number it was exported with. To add a new member, leave email blank');
                }

                $restoring = $existing !== null && $existing->trashed();

                // A deleted member brought back takes a place under the
                // package's member limit, the same as a new one.
                if ($restoring && $newMemberSlots !== null && $newMemberSlots <= 0) {
                    throw new \InvalidArgumentException($memberLimitMessage);
                }

                // The kiosk signs in the first member whose PIN matches, so a
                // PIN someone else already has would check that person in.
                if ($pin !== null) {
                    $this->loadPinBook($gymId);
                    if ($this->pinTakenByOther($pin, $existing ? (int) $existing->id : null)) {
                        throw new \InvalidArgumentException('pin_code is already used by another member. Leave it blank to get a new PIN, or pick a different one');
                    }
                    $attributes['pin_code'] = User::encodePinForStorage($pin);
                }

                // A deleted member comes back with the PIN they had. While
                // they were gone that PIN could have gone to someone else, and
                // two members on one PIN means the kiosk checks in the wrong
                // one. They get a new PIN instead, and the results say so.
                $restoredPin = null;
                $restoredWithNewPin = false;
                if ($restoring && $pin === null) {
                    $this->loadPinBook($gymId);
                    $restoredPin = $existing->revealed_pin;
                    if ($restoredPin !== null && $this->pinTakenByOther($restoredPin, (int) $existing->id)) {
                        $restoredPin = $this->newUniquePin();
                        $attributes['pin_code'] = User::encodePinForStorage($restoredPin);
                        $restoredWithNewPin = true;
                    }
                }

                if ($existing) {
                    // Moving a member to another plan can stop their card or
                    // Direct Debit subscription, and rolling the database back
                    // would not start it again. So a plan change runs on its
                    // own once the rest of the row is saved.
                    $changesPlan = $this->changesPlan($existing, $membershipPlan);

                    // A row is saved whole or not at all. A row that failed
                    // half way used to leave the member changed (or brought
                    // back) while the results called the row failed.
                    DB::transaction(function () use ($existing, $restoring, $email, $attributes, $fingerprintData, $gymId, $changesPlan, $membershipPlan, $membershipStartDate, $membershipEndDate): void {
                        if ($restoring) {
                            $existing->restore();
                        }

                        // Allow imports to replace the placeholder token email with a real email.
                        if ($email !== null && $this->isMissingEmail($existing->email)) {
                            $existing->email = $email;
                            // The gym supplied the address, the same trust the
                            // member form gets. Left unverified, every email to the
                            // member is held back, password reset links included.
                            if ($existing->email_verified_at === null) {
                                $existing->email_verified_at = now();
                            }
                        }

                        $existing->fill($attributes);
                        $existing->save();

                        if ($fingerprintData !== null) {
                            $this->applyFingerprintData($existing, $gymId, $fingerprintData);
                        }

                        if (! $changesPlan) {
                            $this->applyMembershipData(
                                user: $existing,
                                gymId: $gymId,
                                plan: $membershipPlan,
                                membershipStartDate: $membershipStartDate,
                                membershipEndDate: $membershipEndDate
                            );
                        }
                    });

                    if ($restoring) {
                        // Back whatever happens to the plan change below, so
                        // they take their place and their new PIN is shown.
                        if ($newMemberSlots !== null) {
                            $newMemberSlots--;
                        }
                        if ($restoredWithNewPin) {
                            $results['new_pins'][] = $rowNumber;
                        }
                    }

                    if ($pin !== null || $restoredPin !== null) {
                        $this->rememberPin((int) $existing->id, $pin ?? $restoredPin);
                    } elseif ($restoring) {
                        // An old one-way hashed PIN cannot be read back, so it
                        // is only checked against the PINs handed out after it.
                        $this->rememberHashedPin((int) $existing->id, (string) $existing->pin_code);
                    }

                    if ($changesPlan) {
                        try {
                            $this->applyMembershipData(
                                user: $existing,
                                gymId: $gymId,
                                plan: $membershipPlan,
                                membershipStartDate: $membershipStartDate,
                                membershipEndDate: $membershipEndDate
                            );
                        } catch (\Throwable $e) {
                            // The details above are saved; say so, or staff
                            // think nothing on the row went in. The plan may
                            // have changed before the error (the dates are
                            // saved after it), so this does not say it did not.
                            throw new \RuntimeException("The member's details were saved, but their membership could not be updated: ".$this->rowError($e, $gymId, $rowNumber, 'Check the membership columns and import the row again. If it keeps failing, contact our support team'), 0, $e);
                        }
                    }

                    // Counted once the row has gone in whole, so a row is
                    // never both restored and failed.
                    if ($restoring) {
                        $results['restored']++;
                    }
                    $results['updated']++;
                    continue;
                }

                if ($newMemberSlots !== null && $newMemberSlots <= 0) {
                    throw new \InvalidArgumentException($memberLimitMessage);
                }

                if ($pin === null) {
                    // User::generateUniquePin decrypts every member's PIN on
                    // each try, so a file of a few thousand members ran for
                    // hours and died half way. The book is read once and kept
                    // up to date as rows go in.
                    $this->loadPinBook($gymId);
                    $pin = $this->newUniquePin();
                    $attributes['pin_code'] = User::encodePinForStorage($pin);
                }

                // If email is missing, use a stable token so the next sign-on flow can request it.
                $effectiveEmail = $email ?? self::REQUEST_ON_NEXT_SIGNON_TOKEN;

                // Same token approach for photo_path (a missing photo will be requested on next sign-on).
                if (!array_key_exists('photo_path', $attributes) || $attributes['photo_path'] === null) {
                    $attributes['photo_path'] = self::REQUEST_ON_NEXT_SIGNON_TOKEN;
                }

                // The number is unique across every gym on the server, staff
                // accounts and deleted members included, and the look-up
                // above only covers this gym's members. A number taken
                // anywhere else failed the insert and staff were shown the
                // SQL statement as the reason.
                if ($memberNumber !== null && User::withoutGlobalScopes()->where('member_number', $memberNumber)->exists()) {
                    throw new \InvalidArgumentException("member_number {$memberNumber} is already used at another gym or by a staff account, and each number can only be used once. Leave member_number blank to give this member a new number, or use a different one");
                }

                // Taken before the row's transaction. A gym that numbers its
                // members in order locks its gym row to hand out the next
                // number, and inside the transaction that lock was held until
                // the whole row was saved (membership and staff emails too),
                // so kiosk sign-ups and the member form waited on the import.
                // A row that fails later leaves a gap in the numbers, which
                // does no harm.
                $memberNumber ??= User::generateMemberNumber($gymId);

                // The member and their membership go in together or not at
                // all. A membership that failed (no date of birth, a plan not
                // for sale) used to leave a new member behind with none, while
                // the row was reported as failed; staff then added them again
                // by hand. A new member has no card or Direct Debit
                // subscription yet and the membership is marked paid at the
                // gym, so nothing outside the database is touched here.
                $created = DB::transaction(function () use ($attributes, $gymId, $effectiveEmail, $email, $memberNumber, $registrationDate, $fingerprintData, $membershipPlan, $membershipStartDate, $membershipEndDate): User {
                    $created = User::create(array_merge($attributes, [
                        'gym_id' => $gymId,
                        'role' => 'member',
                        'email' => $effectiveEmail,
                        // The gym supplied the address, the same trust the member
                        // form gets. Left unverified, every email to an imported
                        // member was held back, password reset links included, so
                        // they had no way into the portal. The placeholder is not
                        // an address and stays unverified.
                        'email_verified_at' => $email !== null ? now() : null,
                        'member_number' => $memberNumber,
                        // Nobody knows this password (the member sets their own
                        // with a reset link), and 32 random characters need no
                        // slow hash. At the normal cost the hash alone took about a
                        // quarter of a second a row, too slow for a big import.
                        'password' => Hash::make(Str::random(32), ['rounds' => 4]),
                        'is_active' => $attributes['is_active'] ?? true,
                    ]));

                    if ($registrationDate !== null) {
                        $created->created_at = $registrationDate;
                        $created->updated_at = $registrationDate;
                        $created->save();
                    }

                    if ($fingerprintData !== null) {
                        $this->applyFingerprintData($created, $gymId, $fingerprintData);
                    }

                    $this->applyMembershipData(
                        user: $created,
                        gymId: $gymId,
                        plan: $membershipPlan,
                        membershipStartDate: $membershipStartDate,
                        membershipEndDate: $membershipEndDate
                    );

                    return $created;
                });

                $this->rememberPin((int) $created->id, $pin);
                if ($newMemberSlots !== null) {
                    $newMemberSlots--;
                }

                $results['created']++;

            } catch (\Throwable $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'row' => $rowNumber,
                    'error' => $this->rowError($e, $gymId, $rowNumber, 'This row could not be saved. Check its values and import it again. If it keeps failing, contact our support team'),
                ];
            }
        }

        return $results;
    }

    /**
     * What staff are told when a row fails. A database error's own message
     * is the SQL statement with the row's values in it, which tells staff
     * nothing, so it goes to the log and they get $plain instead.
     */
    protected function rowError(\Throwable $e, int $gymId, int $rowNumber, string $plain): string
    {
        if (! $e instanceof QueryException) {
            return $e->getMessage();
        }

        Log::warning('Member import row refused by the database', [
            'gym_id' => $gymId,
            'row' => $rowNumber,
            // The driver's message, without the statement and its values.
            'error' => $e->getPrevious()?->getMessage() ?? $e->getCode(),
        ]);

        return $plain;
    }

    /**
     * The rows that would be written over the member an earlier row of the
     * same file went to: the same email, a different name, and nothing to
     * tell them apart (two rows that each carry their own member_number go
     * to two members). The same name again is a repeated row and is let
     * through. A row refused here is not held against the rows after it.
     *
     * @param  array<int,array<string,mixed>>  $rows
     * @return array<int,int> row index => the earlier row's number in the file
     */
    protected function rowsSharingAnEarlierRowsEmail(array $rows): array
    {
        $otherName = function (array $names, string $name): ?int {
            foreach ($names as $seenName => $rowNumber) {
                if ((string) $seenName !== $name) {
                    return $rowNumber;
                }
            }

            return null;
        };

        $seen = [];
        $clashes = [];

        foreach ($rows as $i => $row) {
            $email = strtolower((string) $this->nullify($row['email'] ?? null));
            $firstName = $this->nullify($row['first_name'] ?? null);
            $lastName = $this->nullify($row['surname'] ?? ($row['last_name'] ?? null));
            if ($email === '' || $email === self::REQUEST_ON_NEXT_SIGNON_TOKEN || $firstName === null || $lastName === null) {
                continue;
            }

            $name = mb_strtolower((string) preg_replace('/\s+/', ' ', $firstName.' '.$lastName));

            // Compared the way sameMemberNumber does. '' is a row without one.
            $number = strtolower((string) $this->nullify($row['member_number'] ?? null));
            if (ctype_digit($number)) {
                $number = ltrim($number, '0') ?: '0';
            }

            $seen[$email] ??= ['any' => [], 'byNumber' => []];
            $clash = $number === ''
                ? $otherName($seen[$email]['any'], $name)
                : ($otherName($seen[$email]['byNumber'][''] ?? [], $name) ?? $otherName($seen[$email]['byNumber'][$number] ?? [], $name));

            if ($clash !== null) {
                $clashes[$i] = $clash;

                continue;
            }

            $seen[$email]['any'][$name] ??= $i + 2;
            $seen[$email]['byNumber'][$number][$name] ??= $i + 2;
        }

        return $clashes;
    }

    /**
     * The member a row is about: by email when the row has one, otherwise by
     * member_number. A row with an email we do not have yet can still name,
     * by member_number, a member saved without an email; the import then
     * fills that email in.
     */
    protected function findExistingMember(int $gymId, ?string $email, ?string $memberNumber): ?User
    {
        $members = fn () => User::withTrashed()
            ->with(['activeMembership.membershipPlan'])
            ->where('gym_id', $gymId)
            ->where('role', 'member');

        if ($email !== null) {
            $byEmail = $this->pickMemberByEmail($members()->where('email', $email)->get(), $memberNumber);

            if ($byEmail) {
                // Email and member_number point at two different members. It
                // can be one person (their old system number, or a number
                // Excel changed) or two (a family sharing one address).
                // Updating would write this row, fingerprint and all, over the
                // other member, so the owner decides which it is.
                $storedNumber = trim((string) $byEmail->member_number);
                if ($memberNumber !== null && $storedNumber !== '' && ! $this->sameMemberNumber($storedNumber, $memberNumber)) {
                    throw new \InvalidArgumentException("email belongs to member {$storedNumber}. If this row is that member, put {$storedNumber} in member_number or leave member_number blank. If it is someone else, give them their own email or leave email blank");
                }

                return $byEmail;
            }
        }

        if ($memberNumber === null) {
            return null;
        }

        $byNumber = $members()->where('member_number', $memberNumber)->first();
        if (! $byNumber) {
            return null;
        }

        if ($email !== null && ! $this->isMissingEmail($byNumber->email)) {
            throw new \InvalidArgumentException("member_number {$memberNumber} belongs to a member with a different email. Change the email on their profile first, or fix the row");
        }

        return $byNumber;
    }

    /**
     * Of the members who have the row's email, the one the row is about: a
     * current member before a deleted one, then the one whose member_number
     * matches the row, then the newest. A member who left and joined again
     * under the same email has a deleted record too, and that is not the one
     * to update or bring back.
     *
     * @param  \Illuminate\Support\Collection<int,User>  $members
     */
    protected function pickMemberByEmail($members, ?string $memberNumber): ?User
    {
        return $members
            ->sortBy(fn (User $member) => [
                $member->trashed() ? 1 : 0,
                $memberNumber !== null && $this->sameMemberNumber((string) $member->member_number, $memberNumber) ? 0 : 1,
                -1 * (int) $member->id,
            ])
            ->first();
    }

    /**
     * Whether two member numbers are the same, ignoring case and the leading
     * zeros a spreadsheet drops from a number like 00123.
     */
    protected function sameMemberNumber(string $stored, string $given): bool
    {
        $stored = trim($stored);
        $given = trim($given);

        if (strcasecmp($stored, $given) === 0) {
            return true;
        }

        return ctype_digit($stored) && ctype_digit($given)
            && ltrim($stored, '0') === ltrim($given, '0');
    }

    /**
     * True when a stored email is blank or the "ask at next sign-on" placeholder.
     */
    protected function isMissingEmail(mixed $email): bool
    {
        if (! is_string($email)) {
            return true;
        }

        $email = strtolower(trim($email));

        return $email === '' || $email === self::REQUEST_ON_NEXT_SIGNON_TOKEN;
    }

    /**
     * Reads every PIN the gym's members hold, once per import. It covers the
     * same members as User::generateUniquePin: this gym, not deleted.
     */
    protected function loadPinBook(int $gymId): void
    {
        if ($this->pinOwners !== null) {
            return;
        }

        $this->pinOwners = [];

        User::query()
            ->where('gym_id', $gymId)
            ->where('role', 'member')
            ->whereNotNull('pin_code')
            ->select(['id', 'pin_code'])
            ->chunkById(500, function ($members): void {
                foreach ($members as $member) {
                    $memberId = (int) $member->id;
                    $pin = $member->revealed_pin;

                    if ($pin !== null) {
                        $this->pinOwners[$pin][$memberId] = $memberId;
                        $this->pinByMember[$memberId] = $pin;
                        continue;
                    }

                    // PINs saved before they were stored encrypted are bcrypt
                    // hashes. They cannot be read back, only checked.
                    $stored = trim((string) $member->pin_code);
                    if (str_starts_with($stored, '$')) {
                        $this->hashedPins[$memberId] = $stored;
                    }
                }
            });
    }

    /**
     * Whether a member other than $exceptMemberId already has this PIN.
     */
    protected function pinTakenByOther(string $pin, ?int $exceptMemberId): bool
    {
        $holders = $this->pinOwners[$pin] ?? [];
        if ($exceptMemberId !== null) {
            unset($holders[$exceptMemberId]);
        }
        if ($holders !== []) {
            return true;
        }

        foreach ($this->hashedPins as $memberId => $hash) {
            if ($memberId === $exceptMemberId) {
                continue;
            }

            try {
                if (Hash::check($pin, $hash)) {
                    return true;
                }
            } catch (\Throwable) {
                // Not a hash this app can check; User::pinInUse skips these too.
            }
        }

        return false;
    }

    /**
     * A new PIN nobody in the gym has, with the same weak-PIN rules as
     * User::generateUniquePin.
     */
    protected function newUniquePin(): string
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $pin = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            if (! User::isWeakPin($pin) && ! $this->pinTakenByOther($pin, null)) {
                return $pin;
            }
        }

        throw new \RuntimeException('Unable to generate a unique PIN code.');
    }

    /**
     * Records the PIN a member now has, so later rows in the same file are
     * checked against it.
     */
    protected function rememberPin(int $memberId, string $pin): void
    {
        if ($this->pinOwners === null) {
            // Not read yet: when it is, it comes from the saved rows.
            return;
        }

        $previous = $this->pinByMember[$memberId] ?? null;
        if ($previous !== null) {
            unset($this->pinOwners[$previous][$memberId]);
            if (($this->pinOwners[$previous] ?? null) === []) {
                unset($this->pinOwners[$previous]);
            }
        }
        unset($this->hashedPins[$memberId]);

        $this->pinOwners[$pin][$memberId] = $memberId;
        $this->pinByMember[$memberId] = $pin;
    }

    /**
     * Records a member whose PIN is an old one-way hash (a deleted member
     * brought back), so PINs handed out later in the file are checked against it.
     */
    protected function rememberHashedPin(int $memberId, string $storedPin): void
    {
        $storedPin = trim($storedPin);
        if ($this->pinOwners === null || ! str_starts_with($storedPin, '$')) {
            return;
        }

        $this->hashedPins[$memberId] = $storedPin;
    }

    /**
     * @return array{0:?string,1:?string} house_number, address
     */
    protected function splitAddressLine1(?string $line1): array
    {
        $line1 = $this->nullify($line1);
        if ($line1 === null) {
            return [null, null];
        }

        if (preg_match('/^\s*(\d+[A-Za-z]?)\s+(.*)$/', $line1, $m) === 1) {
            $house = $this->nullify($m[1] ?? null);
            $addr = $this->nullify($m[2] ?? null);
            return [$house, $addr];
        }

        return [null, $line1];
    }

    protected function parseDateOrNull(mixed $value, string $fieldName): ?string
    {
        $v = $this->nullify($value);
        if ($v === null) {
            return null;
        }

        if (preg_match('/^\d{2}[-\/]\d{2}[-\/]\d{4}$/', $v) === 1) {
            $format = str_contains($v, '/') ? self::CSV_DATE_FORMAT_SLASH : self::CSV_DATE_FORMAT;
            try {
                $date = Carbon::createFromFormat($format, $v);
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException("{$fieldName} must be a valid date in DD-MM-YYYY or DD/MM/YYYY format");
            }

            // Strict validation (PHP DateTime will otherwise "overflow" invalid dates).
            if ($date->format($format) !== $v) {
                throw new \InvalidArgumentException("{$fieldName} must be a valid date in DD-MM-YYYY or DD/MM/YYYY format");
            }

            // Normalize for DB/storage.
            return $date->format('Y-m-d');
        }

        // Backwards-compat: accept ISO dates too (older exports/templates)
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1) {
            try {
                $date = Carbon::createFromFormat('Y-m-d', $v);
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException("{$fieldName} must be a valid date in YYYY-MM-DD format");
            }

            if ($date->format('Y-m-d') !== $v) {
                throw new \InvalidArgumentException("{$fieldName} must be a valid date in YYYY-MM-DD format");
            }

            return $date->format('Y-m-d');
        }

        throw new \InvalidArgumentException("{$fieldName} must be in DD-MM-YYYY or DD/MM/YYYY format");
    }

    protected function applyFingerprintData(User $user, int $gymId, string $fingerprintData): void
    {
        $fingerprintData = trim($fingerprintData);
        if ($fingerprintData === '') {
            return;
        }

        $stored = $fingerprintData;
        if (str_starts_with($fingerprintData, '[')) {
            $decoded = json_decode($fingerprintData, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('fingerprint_data JSON must decode to an array');
            }

            $templates = [];
            foreach ($decoded as $v) {
                if (is_string($v) && trim($v) !== '') {
                    $templates[] = trim($v);
                }
            }

            if (count($templates) === 0) {
                throw new \InvalidArgumentException('fingerprint_data JSON array is empty');
            }

            $stored = json_encode($templates);
        }

        $enrollmentId = "enroll:{$gymId}:{$user->id}";
        $user->update([
            'fingerprint_id' => $enrollmentId,
            'fingerprint_enrolled_at' => now(),
            'has_biometric_enrolled' => true,
            'biometric_template' => $stored,
        ]);
    }

    protected function resolveMembershipPlan(int $gymId, array $row): ?MembershipPlan
    {
        $planIdRaw = $this->nullify($row['membership_plan_id'] ?? null);
        $planNameRaw = $this->nullify($row['membership_plan_name'] ?? null);

        if ($planIdRaw !== null) {
            if (!ctype_digit($planIdRaw)) {
                throw new \InvalidArgumentException('membership_plan_id must be an integer');
            }

            $plan = MembershipPlan::query()
                ->where('gym_id', $gymId)
                ->whereKey((int) $planIdRaw)
                ->first();

            if (!$plan) {
                throw new \InvalidArgumentException("Unknown membership_plan_id: {$planIdRaw}");
            }

            return $plan;
        }

        if ($planNameRaw !== null) {
            $planName = strtolower(trim($planNameRaw));

            // Every column: the membership is priced from this plan. Read
            // without its price, every row naming a plan failed on a null
            // price_paid, after the member had already been created.
            $plan = MembershipPlan::query()
                ->where('gym_id', $gymId)
                ->get();

            $match = $plan->first(function (MembershipPlan $p) use ($planName) {
                return strtolower(trim((string) $p->name)) === $planName;
            });

            if (!$match) {
                throw new \InvalidArgumentException("Unknown membership_plan_name: {$planNameRaw}");
            }

            return $match;
        }

        return null;
    }

    protected function applyMembershipData(
        User $user,
        int $gymId,
        ?MembershipPlan $plan,
        ?string $membershipStartDate,
        ?string $membershipEndDate
    ): void {
        $user->loadMissing(['activeMembership.membershipPlan']);
        $membership = $user->activeMembership;

        // If CSV provides dates but no plan and we have no active membership, we can't create one.
        if (!$membership && ($membershipStartDate !== null || $membershipEndDate !== null) && $plan === null) {
            throw new \InvalidArgumentException('Cannot create membership without membership_plan_id (or membership_plan_name)');
        }

        if ($membership) {
            // expire() only changes our own record. A Direct Debit or card
            // subscription went on taking the monthly payment from a member
            // the kiosk was now turning away. Cancelling on the membership
            // page stops the subscription first, so staff are sent there.
            if ($membershipEndDate !== null && $this->endDateHasPassed($membershipEndDate)) {
                $stillCollecting = app(MembershipRenewalPreferenceService::class)->providersStillCollecting($membership);
                if ($stillCollecting !== []) {
                    $payments = $stillCollecting[0] === 'gocardless' ? 'Direct Debit' : 'card subscription';

                    throw new \InvalidArgumentException("membership_end_date is in the past, but this member's {$payments} is still running and an import cannot stop it. Use Cancel Membership on their membership page, which stops the {$payments} too");
                }
            }

            if ($plan && (int) $membership->membership_plan_id !== (int) $plan->id) {
                $membership = app(MembershipService::class)->changePlan($membership, $plan, true);
            }

            if ($membershipStartDate !== null) {
                $membership->start_date = $membershipStartDate;
            }
            if ($membershipEndDate !== null && ! $this->keepsNoEndDate($membership, $plan ?? $membership->membershipPlan, $membershipEndDate)) {
                $membership->end_date = $membershipEndDate;
            }
            $membership->save();

            if ($membershipEndDate !== null && $this->endDateHasPassed($membershipEndDate)) {
                $membership->expire();
            }

            return;
        }

        if (!$plan) {
            return;
        }

        // A file imported again (to fix the rows that failed, or to finish
        // one that stopped part way) must not add the same membership twice.
        // A membership whose dates had passed was made and expired again on
        // every import, sending the new-member emails each time, and one
        // staff had cancelled since came back as active.
        if ($this->hasMembershipFromRow($user, $plan, $membershipStartDate, $membershipEndDate)) {
            return;
        }

        $options = [
            'payment_method' => 'cash',
            'paid_via_pos' => true,
            // These members are being moved over, not signing up: no "New
            // member registered" email to staff and no welcome email per row.
            'from_import' => true,
        ];
        if ($membershipStartDate !== null) {
            $options['start_date'] = Carbon::createFromFormat('!Y-m-d', $membershipStartDate);
        }

        $created = app(MembershipService::class)->createMembership($user, $plan, $options);

        if ($membershipStartDate !== null) {
            $created->start_date = $membershipStartDate;
        }

        $paidUpToNextBillingDate = $this->nextBillingDateAfterPaidUpTo($created, $plan, $membershipEndDate);
        if ($paidUpToNextBillingDate !== null) {
            // The last day paid for, not the day the membership ends: one
            // that renews by itself has no end date. Kept as one, it let the
            // member in until that day and then turned them away as expired
            // on the day the next payment was due, even once it was taken.
            $created->end_date = null;
        } elseif ($membershipEndDate !== null) {
            $created->end_date = $membershipEndDate;
        }

        $nextBillingDate = $paidUpToNextBillingDate ?? $this->nextBillingDateAfterToday($created, $plan);
        if ($nextBillingDate !== null) {
            $created->next_billing_date = $nextBillingDate->toDateString();
        }
        $created->save();

        if ($membershipEndDate !== null && $this->endDateHasPassed($membershipEndDate)) {
            $created->expire();
        }
    }

    /**
     * Whether a membership ending on this date (Y-m-d) has run out. The end
     * date is the member's last day, as everywhere else (Membership::isExpired).
     * Read with the time of the import, a membership ending today was expired
     * straight away and the member was turned away on a day they had paid for.
     */
    protected function endDateHasPassed(string $membershipEndDate): bool
    {
        return Carbon::createFromFormat('!Y-m-d', $membershipEndDate)->endOfDay()->isPast();
    }

    /**
     * The next payment date for an imported rolling membership that renews by
     * itself, when the file gives the last day the member has paid for: the
     * day after it. Their billing day moves to that day too.
     *
     * The old system may not have billed on the day the member joined (it
     * moved everyone to the 1st, or a pause moved their day), or the member
     * paid some months ahead, so a date counted from the join date could
     * fall before the end of the time they had paid for, and they were
     * charged again for it.
     */
    protected function nextBillingDateAfterPaidUpTo(Membership $membership, MembershipPlan $plan, ?string $membershipEndDate): ?Carbon
    {
        $due = $this->paidUpToNextBillingDate($membership, $plan, $membershipEndDate);
        if ($due === null) {
            return null;
        }

        $membership->billing_day = $due->day;

        return $due;
    }

    /**
     * The day after the file's end date, when that date is read as the last
     * day paid for on a rolling membership that renews by itself. Null when
     * it is not read that way.
     *
     * Only an end date within a year (or one period, on a plan billed less
     * often) is read this way: a member may have paid some months ahead. A
     * later one (a placeholder such as 31-12-2099) is not a paid-up-to date:
     * read as one, the member would not be asked to pay for years. A
     * contract's end date may be when the contract ends, so it is not read
     * this way either.
     */
    protected function paidUpToNextBillingDate(Membership $membership, ?MembershipPlan $plan, ?string $membershipEndDate): ?Carbon
    {
        if (! $plan instanceof MembershipPlan || ! $membership->auto_renew || $plan->isContract() || $membershipEndDate === null) {
            return null;
        }

        if ($this->endDateHasPassed($membershipEndDate)) {
            return null;
        }

        // Laravel's Carbon: MembershipPlan::billingPeriodWindow takes no other.
        $today = \Illuminate\Support\Carbon::today();
        $due = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $membershipEndDate)->addDay();
        [, $oneFullPeriodEnd] = $plan->billingPeriodWindow($today);
        $latest = $oneFullPeriodEnd->copy()->addDay()->startOfDay()
            ->max($today->copy()->addYearNoOverflow()->addDay());
        if ($due->gt($latest)) {
            return null;
        }

        return $due;
    }

    /**
     * Whether a file imported again leaves a membership with no end date: it
     * renews by itself, has none, and the file's end date is the last day
     * paid for, which the first import read that way (applyMembershipData).
     * Written in, it turned the member away as expired from the day after.
     * One cancelled for the end of its period takes the file's date as
     * before.
     */
    protected function keepsNoEndDate(Membership $membership, ?MembershipPlan $plan, string $membershipEndDate): bool
    {
        return $membership->end_date === null
            && ! $membership->hasScheduledCancellation()
            && $this->paidUpToNextBillingDate($membership, $plan, $membershipEndDate) !== null;
    }

    /**
     * The next payment date for an imported membership that renews by itself,
     * when the one counted from its start date has already gone.
     *
     * Gyms moving from another system give the date each member joined,
     * often years ago. One period on from that was long past, so the member
     * was overdue and refused at the door straight after the import, and the
     * nightly run marked them unpaid for a period the old system had already
     * collected. The payments so far were taken there, so the next one falls
     * on the member's usual day, counted on in whole periods from the start.
     * Today is skipped: the old system may have taken today's payment.
     */
    protected function nextBillingDateAfterToday(Membership $membership, MembershipPlan $plan): ?Carbon
    {
        if (! $membership->auto_renew || ! $membership->next_billing_date instanceof \DateTimeInterface) {
            return null;
        }

        // Laravel's Carbon: MembershipPlan::billingPeriodWindow takes no other.
        $today = \Illuminate\Support\Carbon::today();
        $due = \Illuminate\Support\Carbon::instance($membership->next_billing_date)->startOfDay();
        if ($due->gt($today)) {
            return null;
        }

        // Stepped the way the nightly run moves a due date on, so the billing
        // day comes back after a short month. The cap only stops a plan with
        // a broken period from looping: a daily plan started ten years ago
        // takes under 4,000 steps.
        $billingDay = MembershipPlan::billingDayFor($membership);
        for ($step = 0; $step < 10000 && $due->lte($today); $step++) {
            [, $periodEnd] = $plan->billingPeriodWindow($due, $billingDay);
            $due = $periodEnd->copy()->addDay()->startOfDay();
        }

        return $due->gt($today) ? $due : $today->copy()->addDay();
    }

    /**
     * Whether the row moves a member whose membership is running onto a
     * different plan, which applyMembershipData does through
     * MembershipService::changePlan.
     */
    protected function changesPlan(User $member, ?MembershipPlan $plan): bool
    {
        if ($plan === null) {
            return false;
        }

        $member->loadMissing(['activeMembership.membershipPlan']);
        $membership = $member->activeMembership;

        return $membership !== null && (int) $membership->membership_plan_id !== (int) $plan->id;
    }

    /**
     * Whether the member already has the membership this row describes: the
     * same plan with the same dates, whatever its status now. A row without
     * dates only names a plan, which does not say which membership it means,
     * so a member whose last one ran out is still given a new one.
     */
    protected function hasMembershipFromRow(User $user, MembershipPlan $plan, ?string $membershipStartDate, ?string $membershipEndDate): bool
    {
        if ($membershipStartDate === null && $membershipEndDate === null) {
            return false;
        }

        return $user->memberships()
            ->where('membership_plan_id', $plan->id)
            ->when($membershipStartDate !== null, fn ($query) => $query->whereDate('start_date', $membershipStartDate))
            ->when($membershipEndDate !== null, fn ($query) => $query->where(function ($query) use ($membershipEndDate): void {
                $query->whereDate('end_date', $membershipEndDate)
                    // Imported renewing by itself, with the file's end date
                    // read as the last day paid for, so it has none.
                    ->orWhere(fn ($query) => $query->whereNull('end_date')->where('auto_renew', true));
            }))
            ->exists();
    }

    /**
     * @return array<int,array<string,string|null>>
     */
    protected function parseCsvFile(UploadedFile $csvFile): array
    {
        $handle = fopen($csvFile->getRealPath(), 'r');
        if ($handle === false) {
            throw new \RuntimeException('Unable to read uploaded file');
        }

        // Our export starts with a byte order mark so Excel reads it as UTF-8.
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $headerRow = fgetcsv($handle);
        if ($headerRow === false || $headerRow === null) {
            fclose($handle);
            throw new \InvalidArgumentException('CSV is empty or missing headers');
        }

        $headers = array_map(fn ($h) => $this->normalizeHeader((string) $this->decodeCell($h)), $headerRow);

        $rows = [];
        while (($data = fgetcsv($handle)) !== false) {
            if ($data === [null] || $data === null) {
                continue;
            }

            $row = [];
            foreach ($headers as $idx => $key) {
                if ($key === '') {
                    continue;
                }
                // Our export puts an apostrophe in front of cells a spreadsheet
                // would run as formulas (a phone like "+44 ..." or a name like
                // "-Ann"). Take it off here so an export imported back stores
                // the value as it was, not with a stray apostrophe.
                $row[$key] = array_key_exists($idx, $data)
                    ? $this->nullify(CsvCell::unwrap($data[$idx] === null ? null : trim($this->decodeCell($data[$idx]))))
                    : null;
            }

            // Skip completely empty lines.
            $nonEmpty = array_filter($row, fn ($v) => $v !== null && $v !== '');
            if (!$nonEmpty) {
                continue;
            }

            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }

    /**
     * One cell as UTF-8. Excel's plain "CSV (Comma delimited)" saves what the
     * owner types in Windows-1252, so a name like "Zoë" arrives as bytes that
     * are not UTF-8 and failed the row with a database error. Cells that are
     * already UTF-8 are left alone: an exported file edited in Excel keeps the
     * untouched cells in UTF-8, and converting the whole file turned every
     * "José" in it into "JosÃ©".
     */
    protected function decodeCell(mixed $cell): string
    {
        $cell = (string) $cell;

        if ($cell === '' || mb_check_encoding($cell, 'UTF-8')) {
            return $cell;
        }

        return mb_convert_encoding($cell, 'UTF-8', 'Windows-1252');
    }

    protected function normalizeHeader(string $header): string
    {
        // Strip UTF-8 BOM if present.
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
        $header = trim($header);
        $header = strtolower($header);
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? $header;
        $header = trim($header, '_');

        return $header;
    }

    protected function nullify(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /**
     * The is_active cell: null when blank (not given), otherwise yes or no.
     * Anything else fails the row rather than being read as "no", which
     * switched the member off.
     */
    protected function parseActiveFlag(mixed $value): ?bool
    {
        $v = $this->nullify($value);
        if ($v === null) {
            return null;
        }

        $v = strtolower($v);
        if (in_array($v, ['1', 'true', 'yes', 'y', 'on', 'active'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'n', 'off', 'inactive'], true)) {
            return false;
        }

        throw new \InvalidArgumentException('is_active must be 1 or 0, or left blank');
    }
}

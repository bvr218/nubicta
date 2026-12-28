<?php

namespace App\Services\Banks;

use App\Models\BankAccount;
use App\Models\Contact;
use App\Services\Accounting\AccountResolver;
use App\Services\Ai\AiClient;
use App\Services\Documents\JournalRegistrar;
use App\Services\Documents\Numbering;
use App\Support\CurrentCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Conciliacion bancaria: importa el extracto, cruza contra el auxiliar de la cuenta y contabiliza las partidas del banco. */
class BankReconciler
{
    public const DAYS = 3;
    private const INTERBANK_DAYS = 5;

    public function __construct(
        private readonly BancolombiaStatementParser $parser,
        private readonly BankPdfStatementConverter $pdfConverter,
        private readonly AccountResolver $accounts,
    ) {}

    /**
     * @param list<array{path:string, mime:string, name:string}> $pdfPages
     * @return array{statement_id:int, new:int, duplicated:int, format:string, matched:int}
     */
    public function import(BankAccount $bank, ?string $path, string $name, ?int $year = null, ?string $additionalInstructions = null, array $pdfPages = []): array
    {
        $diagnosticId = null;
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf') {
            if ($path === null) {
                throw new RuntimeException('No se recibió el archivo PDF original para extraer su texto.');
            }
            $conversion = $this->pdfConverter->convert($path, $pdfPages, AiClient::forCurrentCompany(), (int) $bank->company_id, $name, $additionalInstructions);
            $diagnosticId = $conversion['diagnostic_id'];
            $parsed = $this->parser->parseText($conversion['tsv'], $year);
            $parsed['format'] = 'PDF procesado con IA';
        } else {
            if ($path === null) {
                throw new RuntimeException('No se recibió el archivo del extracto.');
            }
            $parsed = $this->parser->parse($path, $name, $year);
        }
        $lines = $parsed['lines'];

        return DB::transaction(function () use ($bank, $name, $parsed, $lines, $diagnosticId) {
            $statementId = DB::table('bank_statements')->insertGetId([
                'company_id' => $bank->company_id, 'bank_account_id' => $bank->id, 'file_name' => mb_substr($name, 0, 250), 'format' => $parsed['format'],
                'period_from' => $lines[0]['date'], 'period_to' => end($lines)['date'],
                'opening_balance' => $parsed['opening'], 'closing_balance' => $parsed['closing'], 'lines_count' => count($lines),
                'ai_diagnostic_id' => $diagnosticId,
                'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $seen = [];
            $new = 0;
            foreach ($lines as $l) {
                $key = implode('|', [$l['date'], number_format($l['amount'], 2, '.', ''), mb_strtoupper((string) $l['description']), $l['reference'], $l['document'], $l['balance']]);
                $seen[$key] = ($seen[$key] ?? 0) + 1;
                $new += DB::table('bank_statement_lines')->insertOrIgnore([
                    'bank_statement_id' => $statementId, 'company_id' => $bank->company_id, 'bank_account_id' => $bank->id,
                    'date' => $l['date'], 'description' => $l['description'], 'branch' => $l['branch'], 'reference' => $l['reference'],
                    'document' => $l['document'], 'amount' => $l['amount'], 'balance' => $l['balance'],
                    'fingerprint' => sha1($key.'#'.$seen[$key]), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('bank_statements')->where('id', $statementId)->update(['lines_count' => $new]);
            if (! $new && $diagnosticId === null) {
                DB::table('bank_statements')->where('id', $statementId)->delete();
            }
            $matched = $this->autoMatch($bank, $lines[0]['date'], end($lines)['date']);

            return ['statement_id' => $statementId, 'new' => $new, 'duplicated' => count($lines) - $new, 'format' => $parsed['format'], 'matched' => $matched];
        });
    }

    /** Cruza por valor exacto y fecha (+/- 3 dias), prefiriendo la fecha mas cercana y luego el documento con el mismo numero. */
    public function autoMatch(BankAccount $bank, string $from, string $to): int
    {
        return DB::transaction(function () use ($bank, $from, $to): int {
            $lines = DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bank_statement_lines_matches as m')
                    ->whereColumn('m.bank_statement_line_id', 'bank_statement_lines.id'))
                ->whereBetween('date', [$from, $to])->orderBy('date')->orderBy('id')->lockForUpdate()->get();
            if ($lines->isEmpty()) {
                return 0;
            }

            $taken = $this->matchedLedgerIds($bank);
            $candidates = DB::table('ledger_lines')->where('company_id', $bank->company_id)->where('account_id', $bank->account_id)
                ->whereBetween('date', [Carbon::parse($from)->subDays(self::DAYS)->toDateString(), Carbon::parse($to)->addDays(self::DAYS)->toDateString()])
                ->lockForUpdate()->get(['id', 'date', 'document', 'debit', 'credit'])
                ->reject(fn ($c) => isset($taken[$c->id]))
                ->groupBy(fn ($c) => number_format((float) $c->debit - (float) $c->credit, 2, '.', ''));

            $count = 0;
            foreach ($lines as $l) {
                $key = number_format((float) $l->amount, 2, '.', '');
                $pool = $candidates->get($key);
                if (! $pool || $pool->isEmpty()) {
                    continue;
                }
                $best = $pool->map(fn ($c) => [$c, abs(Carbon::parse($c->date)->diffInDays(Carbon::parse($l->date)))])
                    ->filter(fn ($p) => $p[1] <= self::DAYS)
                    ->sortBy(fn ($p) => $p[1] * 10 + ($l->document && str_ends_with((string) $p[0]->document, '-'.$l->document) ? 0 : 1))
                    ->first();
                if (! $best) {
                    continue;
                }
                $this->createMatch($l->id, $best[0]->id, 'auto');
                $candidates->put($key, $pool->reject(fn ($c) => $c->id === $best[0]->id)->values());
                $count++;
            }

            return $count;
        });
    }

    /**
     * @param list<int> $bankLineIds
     * @param list<int> $ledgerLineIds
     */
    public function match(array $bankLineIds, array $ledgerLineIds): void
    {
        $bankLineIds = array_values(array_unique($bankLineIds));
        $ledgerLineIds = array_values(array_unique($ledgerLineIds));

        if (! $bankLineIds && ! $ledgerLineIds) {
            throw new RuntimeException('Selecciona al menos un movimiento para conciliar.');
        }

        DB::transaction(function () use ($bankLineIds, $ledgerLineIds): void {
            $bankLines = $bankLineIds
                ? DB::table('bank_statement_lines')->whereIn('id', $bankLineIds)->lockForUpdate()->get()
                : collect();
            if ($bankLineIds && $bankLines->count() !== count($bankLineIds)) {
                throw new RuntimeException('Uno o más movimientos del extracto ya no están disponibles.');
            }
            if ($bankLines->isNotEmpty() && $bankLines->pluck('bank_account_id')->unique()->count() !== 1) {
                throw new RuntimeException('Selecciona movimientos de una sola cuenta bancaria.');
            }
            if ($bankLineIds && DB::table('bank_statement_lines_matches')->whereIn('bank_statement_line_id', $bankLineIds)->exists()) {
                throw new RuntimeException('Uno o más movimientos del extracto ya están conciliados.');
            }

            $ledgerLines = $ledgerLineIds
                ? DB::table('ledger_lines')->whereIn('id', $ledgerLineIds)->where('company_id', CurrentCompany::id())
                    ->lockForUpdate()->get()
                : collect();
            if ($ledgerLineIds && $ledgerLines->count() !== count($ledgerLineIds)) {
                throw new RuntimeException('Uno o más movimientos contables no pertenecen a esta empresa.');
            }

            if ($bankLines->isNotEmpty()) {
                $bank = BankAccount::query()->findOrFail($bankLines->first()->bank_account_id);
            } else {
                if ($ledgerLines->pluck('account_id')->unique()->count() !== 1) {
                    throw new RuntimeException('Selecciona movimientos contables de una sola cuenta bancaria.');
                }
                $bank = BankAccount::query()->where('account_id', $ledgerLines->first()->account_id)->first()
                    ?? throw new RuntimeException('Los movimientos contables no pertenecen a una cuenta bancaria.');
            }
            if ($ledgerLines->contains(fn ($line) => (int) $line->account_id !== (int) $bank->account_id)) {
                throw new RuntimeException('Uno o más movimientos contables no pertenecen a esta cuenta bancaria.');
            }
            if ($ledgerLineIds && DB::table('bank_statement_lines_matches')->whereIn('ledger_line_id', $ledgerLineIds)->exists()) {
                throw new RuntimeException('Uno o más movimientos contables ya están conciliados.');
            }

            $bankTotal = round((float) $bankLines->sum('amount'), 2);
            $ledgerTotal = round((float) $ledgerLines->sum(fn ($line) => (float) $line->debit - (float) $line->credit), 2);
            $difference = round($bankTotal - $ledgerTotal, 2);
            if (! $bankLineIds || ! $ledgerLineIds) {
                $selectedTotal = $bankLineIds ? $bankTotal : $ledgerTotal;
                if ($selectedTotal !== 0.0) {
                    throw new RuntimeException('Los movimientos de un solo lado solo se pueden conciliar cuando suman cero.');
                }
            } elseif ($difference !== 0.0) {
                throw new RuntimeException('Los valores seleccionados no coinciden. Diferencia: '.number_format($difference, 2, '.', ',').'.');
            }

            $groupId = (string) Str::uuid();
            $now = now();
            $matches = [];
            if (! $ledgerLineIds) {
                foreach ($bankLines as $bankLine) {
                    $matches[] = [
                        'bank_statement_line_id' => $bankLine->id,
                        'ledger_line_id' => null,
                        'match_group_id' => $groupId,
                        'match_type' => 'zero',
                        'journal_entry_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            } elseif (! $bankLineIds) {
                foreach ($ledgerLines as $ledgerLine) {
                    $matches[] = [
                        'bank_statement_line_id' => null,
                        'ledger_line_id' => $ledgerLine->id,
                        'match_group_id' => $groupId,
                        'match_type' => 'zero',
                        'journal_entry_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            } else {
                foreach ($bankLines as $bankLine) {
                    foreach ($ledgerLines as $ledgerLine) {
                        $matches[] = [
                            'bank_statement_line_id' => $bankLine->id,
                            'ledger_line_id' => $ledgerLine->id,
                            'match_group_id' => $groupId,
                            'match_type' => 'manual',
                            'journal_entry_id' => null,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
            }
            DB::table('bank_statement_lines_matches')->insert($matches);
        });
    }

    /**
     * @param iterable<object> $lines
     * @return array<int,array{id:int,bank_id:int,bank_name:string,account_id:int,account_label:string,date:string}>
     */
    public function interbankSuggestions(BankAccount $bank, iterable $lines): array
    {
        $lines = collect($lines)->values();
        if ($lines->isEmpty()) {
            return [];
        }

        $from = $lines->min('date');
        $to = $lines->max('date');
        $candidates = DB::table('bank_statement_lines as s')
            ->join('bank_accounts as b', 'b.id', '=', 's.bank_account_id')
            ->join('accounts as a', 'a.id', '=', 'b.account_id')
            ->where('s.company_id', $bank->company_id)
            ->where('s.bank_account_id', '!=', $bank->id)
            ->where('b.active', true)->where('b.kind', '!=', 'caja')
            ->whereBetween('s.date', [Carbon::parse($from)->subDays(self::INTERBANK_DAYS)->toDateString(), Carbon::parse($to)->addDays(self::INTERBANK_DAYS)->toDateString()])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bank_statement_lines_matches as m')
                ->whereColumn('m.bank_statement_line_id', 's.id'))
            ->get(['s.id', 's.bank_account_id', 's.date', 's.amount', 'b.name as bank_name', 'b.account_id', 'a.code', 'a.name as account_name']);

        $suggestions = [];
        foreach ($lines as $line) {
            $amount = round((float) $line->amount, 2);
            if ($amount == 0.0) {
                continue;
            }

            $best = $candidates->filter(function ($candidate) use ($line, $amount): bool {
                if (round((float) $candidate->amount, 2) !== -$amount) {
                    return false;
                }

                if ($amount < 0) {
                    return $candidate->amount > 0 && $candidate->date >= $line->date
                        && $candidate->date <= Carbon::parse($line->date)->addDays(self::INTERBANK_DAYS)->toDateString();
                }

                return $candidate->amount < 0 && $candidate->date <= $line->date
                    && $candidate->date >= Carbon::parse($line->date)->subDays(self::INTERBANK_DAYS)->toDateString();
            })->sortBy(fn ($candidate) => [
                abs(Carbon::parse($line->date)->diffInDays(Carbon::parse($candidate->date))),
                $candidate->bank_name,
                $candidate->id,
            ])->first();

            if ($best) {
                $suggestions[$line->id] = [
                    'id' => (int) $best->id,
                    'bank_id' => (int) $best->bank_account_id,
                    'bank_name' => $best->bank_name,
                    'account_id' => (int) $best->account_id,
                    'account_label' => $best->code.' - '.$best->account_name,
                    'date' => $best->date,
                ];
            }
        }

        return $suggestions;
    }

    /** Contabiliza una transferencia entre dos extractos y concilia ambos renglones con el mismo comprobante. */
    public function postInterbank(int $lineId, int $counterpartLineId, ?int $accountId = null): string
    {
        return DB::transaction(function () use ($lineId, $counterpartLineId, $accountId): string {
            if ($lineId === $counterpartLineId) {
                throw new RuntimeException('Selecciona dos movimientos de bancos diferentes.');
            }

            $lines = DB::table('bank_statement_lines')->whereIn('id', [$lineId, $counterpartLineId])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($lines->count() !== 2) {
                throw new RuntimeException('Uno o ambos movimientos del extracto ya no están disponibles.');
            }
            if (DB::table('bank_statement_lines_matches')->whereIn('bank_statement_line_id', [$lineId, $counterpartLineId])->exists()) {
                throw new RuntimeException('Uno o ambos movimientos ya están conciliados.');
            }

            $banks = BankAccount::query()->whereIn('id', $lines->pluck('bank_account_id'))->lockForUpdate()->get()->keyBy('id');
            if ($banks->count() !== 2 || $banks->pluck('company_id')->unique()->count() !== 1
                || (int) $banks->pluck('company_id')->first() !== (int) $lines->pluck('company_id')->first()) {
                throw new RuntimeException('Los movimientos no pertenecen a dos bancos de la misma empresa.');
            }
            if ($banks->contains(fn ($bank) => ! $bank->active || $bank->kind === 'caja')) {
                throw new RuntimeException('Los movimientos deben pertenecer a bancos activos.');
            }
            $first = $lines->get($lineId);
            $second = $lines->get($counterpartLineId);
            if ($first->bank_account_id === $second->bank_account_id) {
                throw new RuntimeException('Los movimientos deben pertenecer a bancos diferentes.');
            }

            $firstAmount = round((float) $first->amount, 2);
            $secondAmount = round((float) $second->amount, 2);
            if ($firstAmount == 0.0 || $firstAmount !== -$secondAmount) {
                throw new RuntimeException('Los movimientos interbancarios deben tener el mismo valor y signo contrario.');
            }
            $senderLine = $firstAmount < 0 ? $first : $second;
            $receiverLine = $firstAmount > 0 ? $first : $second;
            if ($receiverLine->date < $senderLine->date
                || $receiverLine->date > Carbon::parse($senderLine->date)->addDays(self::INTERBANK_DAYS)->toDateString()) {
                throw new RuntimeException('La fecha del movimiento que recibe debe estar entre la fecha de envío y los '.self::INTERBANK_DAYS.' días siguientes.');
            }

            $senderBank = $banks->get($senderLine->bank_account_id);
            $receiverBank = $banks->get($receiverLine->bank_account_id);
            $counterpartBank = $banks->get($second->bank_account_id);
            if ($accountId !== null && $accountId !== (int) $counterpartBank->account_id) {
                throw new RuntimeException('La cuenta contable seleccionada no corresponde al otro banco.');
            }

            $contact = Contact::query()->where('identification', config('accounting.bank_contact'))->value('id');
            $amount = abs($firstAmount);
            $type = app(Numbering::class)->journalType('1', 'Comprobante contable');
            $je = app(JournalRegistrar::class)->journal([
                'document_type' => $type->id,
                'date' => $senderLine->date,
                'observations' => 'Conciliación interbancaria '.$senderBank->name.' a '.$receiverBank->name,
                'items' => [
                    ['account_id' => $receiverBank->account_id, 'contact_id' => $contact, 'description' => 'Interbancario - '.$senderBank->name, 'debit' => $amount, 'credit' => 0],
                    ['account_id' => $senderBank->account_id, 'contact_id' => $contact, 'description' => 'Interbancario - '.$receiverBank->name, 'debit' => 0, 'credit' => $amount],
                ],
            ]);

            $ledgerLines = DB::table('ledger_lines')->where('company_id', $senderBank->company_id)->where('document', $je->name)
                ->get(['id', 'account_id', 'debit', 'credit']);
            $groupId = (string) Str::uuid();
            foreach ([$first, $second] as $line) {
                $expected = round((float) $line->amount, 2);
                $ledgerLine = $ledgerLines->first(fn ($ledger) => (int) $ledger->account_id === (int) $banks->get($line->bank_account_id)->account_id
                    && round((float) $ledger->debit - (float) $ledger->credit, 2) === $expected);
                if (! $ledgerLine) {
                    throw new RuntimeException('No fue posible encontrar el movimiento bancario contabilizado.');
                }
                $this->createMatch((int) $line->id, (int) $ledgerLine->id, 'interbank', $je->id, $groupId);
            }

            return $je->name;
        });
    }

    public function unmatch(?int $lineId, ?string $matchGroupId = null): void
    {
        DB::transaction(function () use ($lineId, $matchGroupId): void {
            $query = DB::table('bank_statement_lines_matches')->lockForUpdate();
            $match = $matchGroupId
                ? $query->where('match_group_id', $matchGroupId)->first()
                : ($lineId ? $query->where('bank_statement_line_id', $lineId)->first() : null);
            if ($match) {
                DB::table('bank_statement_lines_matches')->where('match_group_id', $match->match_group_id)->delete();
            }
        });
    }

    /** Contabiliza una partida del extracto que no esta en libros (4x1000, cuota de manejo, intereses...) y la deja conciliada. */
    public function post(int $lineId, string $concept, ?int $accountId = null, ?int $contactId = null): string
    {
        $line = DB::table('bank_statement_lines')->find($lineId) ?? throw new RuntimeException('Movimiento del extracto no encontrado.');
        if (DB::table('bank_statement_lines_matches')->where('bank_statement_line_id', $line->id)->exists()) {
            throw new RuntimeException('El movimiento ya está conciliado.');
        }
        $bank = BankAccount::query()->findOrFail($line->bank_account_id);
        $def = config("accounting.bank_concepts.$concept") ?? throw new RuntimeException('Concepto no válido.');
        $counter = $accountId ?: ($def['account'] ? $this->accounts->id($def['account']) : null);
        if (! $counter) {
            throw new RuntimeException('Selecciona la cuenta contable de contrapartida.');
        }
        $requiresThirdParty = DB::table('accounts')->whereIn('id', [$bank->account_id, $counter])
            ->where(fn ($query) => $query->where('requires_third_party', true)->orWhereNotNull('due_type'))
            ->exists();
        $contact = $contactId;
        if ($requiresThirdParty) {
            $bankNit = trim((string) $bank->bank_nit);
            if ($bankNit === '') {
                throw new RuntimeException('Diligencia el NIT del banco en la forma de pago asociada antes de contabilizar.');
            }
            $contact = $contactId
                ? Contact::query()->whereKey($contactId)->where('identification', $bankNit)->where('branch_office', 0)->value('id')
                : null;
            $contact ??= Contact::query()->where('identification', $bankNit)->where('branch_office', 0)->value('id');
            $contact ??= $this->bankContact($bank, $bankNit)->id;
        }
        $amount = abs((float) $line->amount);
        $income = (float) $line->amount > 0;
        $description = mb_substr(trim(($def['label'] ?? '').' - '.($line->description ?? '')), 0, 190);
        $type = app(Numbering::class)->journalType('1', 'Comprobante contable');

        return DB::transaction(function () use ($line, $bank, $counter, $contact, $amount, $income, $description, $type) {
            $je = app(JournalRegistrar::class)->journal([
                'document_type' => $type->id, 'date' => $line->date, 'observations' => 'Conciliación bancaria '.$bank->name.': '.$line->description,
                'items' => [
                    ['account_id' => $bank->account_id, 'contact_id' => $contact, 'description' => $description, 'debit' => $income ? $amount : 0, 'credit' => $income ? 0 : $amount],
                    ['account_id' => $counter, 'contact_id' => $contact, 'description' => $description, 'debit' => $income ? 0 : $amount, 'credit' => $income ? $amount : 0],
                ],
            ]);
            $ledgerId = DB::table('ledger_lines')->where('company_id', $bank->company_id)->where('document', $je->name)->where('account_id', $bank->account_id)->value('id');
            if (! $ledgerId) {
                throw new RuntimeException('No fue posible encontrar el movimiento bancario contabilizado.');
            }
            $this->createMatch($line->id, (int) $ledgerId, 'created', $je->id);

            return $je->name;
        });
    }

    private function bankContact(BankAccount $bank, string $identification): Contact
    {
        return Contact::query()->firstOrCreate(
            ['company_id' => $bank->company_id, 'identification' => $identification, 'branch_office' => 0],
            ['is_other' => true, 'person_type' => 'juridica', 'identification_type' => '31', 'business_name' => $bank->name],
        );
    }

    /** Sugerencia de concepto segun la descripcion del extracto. */
    public static function suggest(?string $description, float $amount): string
    {
        $d = ' '.mb_strtoupper(\Illuminate\Support\Str::ascii((string) $description)).' ';
        foreach (config('accounting.bank_concepts') as $key => $def) {
            foreach ($def['keywords'] as $k) {
                if (str_contains($d, mb_strtoupper(\Illuminate\Support\Str::ascii($k)))) {
                    if ($key === 'interest_income' && $amount < 0) {
                        continue;
                    }

                    return $key;
                }
            }
        }

        return 'other';
    }

    /** @return array<int,true> */
    private function matchedLedgerIds(BankAccount $bank): array
    {
        return DB::table('bank_statement_lines_matches as m')->join('ledger_lines as l', 'l.id', '=', 'm.ledger_line_id')
            ->where('l.company_id', $bank->company_id)->where('l.account_id', $bank->account_id)
            ->pluck('m.ledger_line_id')->flip()->map(fn () => true)->all();
    }

    private function createMatch(int $bankLineId, int $ledgerLineId, string $type, ?int $journalEntryId = null, ?string $matchGroupId = null): void
    {
        DB::table('bank_statement_lines_matches')->insert([
            'bank_statement_line_id' => $bankLineId,
            'ledger_line_id' => $ledgerLineId,
            'match_group_id' => $matchGroupId ?? (string) Str::uuid(),
            'match_type' => $type,
            'journal_entry_id' => $journalEntryId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Resumen al corte: saldo en libros + partidas del banco sin registrar - registros sin reflejar en el banco = saldo del extracto. */
    public function summary(BankAccount $bank, string $until): array
    {
        $first = DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)->min('date');
        $book = $bank->balance($until);
        $lastLine = DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)->where('date', '<=', $until)
            ->whereNotNull('balance')->orderByDesc('date')->orderByDesc('id')->first();
        $statementBalance = $lastLine ? (float) $lastLine->balance : null;
        if ($statementBalance === null && $first) {
            $opening = DB::table('bank_statements')->where('bank_account_id', $bank->id)->whereNotNull('opening_balance')->orderBy('period_from')->value('opening_balance');
            if ($opening !== null) {
                $statementBalance = (float) $opening + (float) DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)->where('date', '<=', $until)->sum('amount');
            }
        }

        $bankOnly = $first ? DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bank_statement_lines_matches as m')
                ->whereColumn('m.bank_statement_line_id', 'bank_statement_lines.id'))
            ->where('date', '<=', $until)
            ->orderBy('date')->get() : collect();
        $taken = $this->matchedLedgerIds($bank);
        $monthStart = Carbon::parse($until)->startOfMonth()->toDateString();
        $bookOnly = DB::table('ledger_lines')->where('company_id', $bank->company_id)->where('account_id', $bank->account_id)
            ->whereBetween('date', [$monthStart, $until])->orderBy('date')->orderBy('id')
            ->get(['id', 'date', 'document', 'document_type', 'identification', 'contact_name', 'debit', 'credit'])
            ->reject(fn ($l) => isset($taken[$l->id]))->values();

        $bankOnlySum = round((float) $bankOnly->sum('amount'), 2);
        $bookOnlySum = round((float) $bookOnly->sum(fn ($l) => (float) $l->debit - (float) $l->credit), 2);
        $reconciled = round($book + $bankOnlySum - $bookOnlySum, 2);

        return [
            'from' => $first, 'until' => $until, 'book' => round($book, 2), 'statement' => $statementBalance,
            'bank_only' => $bankOnly, 'bank_only_sum' => $bankOnlySum,
            'book_only' => $bookOnly, 'book_only_sum' => $bookOnlySum,
            'reconciled' => $reconciled, 'difference' => $statementBalance === null ? null : round($statementBalance - $reconciled, 2),
        ];
    }
}

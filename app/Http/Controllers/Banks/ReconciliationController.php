<?php

namespace App\Http\Controllers\Banks;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\DashboardController;
use App\Models\BankAccount;
use App\Services\Banks\BancolombiaStatementParser;
use App\Services\Banks\BankPdfAiDiagnosticException;
use App\Services\Banks\BankPdfStatementConverter;
use App\Services\Banks\BankReconciler;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReconciliationController extends Controller
{
    public function __construct(private readonly BankReconciler $reconciler) {}

    public function index(Request $request): Response
    {
        BankAccount::syncFromPaymentMethods(CurrentCompany::id());
        $banks = BankAccount::query()->where('active', true)->where('kind', '!=', 'caja')->with('account:id,code')->orderBy('id')->get();
        $bank = $banks->firstWhere('id', $request->integer('cuenta')) ?? $banks->first();
        $until = $request->input('corte') ?: ($bank ? (DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)->max('date') ?? now()->toDateString()) : now()->toDateString());
        $instructionSettings = $banks->isEmpty() ? collect() : DB::table('app_settings')
            ->where('company_id', CurrentCompany::id())
            ->whereIn('key', $banks->map(fn ($b) => "ia/bank/{$b->id}"))
            ->pluck('value', 'key');
        $bankInstructions = $banks->mapWithKeys(function ($b) use ($instructionSettings) {
            $instructions = json_decode((string) $instructionSettings->get("ia/bank/{$b->id}"), true);

            return [$b->id => is_string($instructions) ? $instructions : ''];
        });

        $summary = $bank ? $this->reconciler->summary($bank, $until) : null;
        $interbankSuggestions = $bank && $summary
            ? $this->reconciler->interbankSuggestions($bank, $summary['bank_only'])
            : [];
        $monthStart = substr($until, 0, 7).'-01';
        $matched = collect();
        if ($bank) {
            $matchedIds = DB::table('bank_statement_lines as s')
                ->where('s.bank_account_id', $bank->id)->whereBetween('s.date', [$monthStart, $until])
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('bank_statement_lines_matches as m')
                    ->whereColumn('m.bank_statement_line_id', 's.id'))
                ->orderByDesc('s.date')->orderByDesc('s.id')->limit(300)->pluck('s.id');
            $matched = DB::table('bank_statement_lines_matches as m')
                ->join('bank_statement_lines as s', 's.id', '=', 'm.bank_statement_line_id')
                ->leftJoin('ledger_lines as l', 'l.id', '=', 'm.ledger_line_id')
                ->whereIn('s.id', $matchedIds)
                ->orderByDesc('s.date')->orderByDesc('s.id')
                ->get(['s.id', 's.date', 's.description', 's.amount', 'm.match_type', 'm.match_group_id', 'l.document', 'l.date as book_date', 'l.contact_name'])
                ->groupBy('id')->map(fn ($group) => [
                    'id' => $group->first()->id,
                    'match_group_id' => $group->first()->match_group_id,
                    'date' => $group->first()->date,
                    'description' => $group->first()->description,
                    'amount' => (float) $group->first()->amount,
                    'match_type' => $group->first()->match_type,
                    'document' => $group->pluck('document')->filter()->unique()->implode(', '),
                    'book_date' => $group->pluck('book_date')->filter()->unique()->implode(', '),
                    'contact_name' => $group->pluck('contact_name')->filter()->unique()->implode(', '),
                ])->values();
            $ledgerOnlyGroupIds = DB::table('bank_statement_lines_matches as m')
                ->join('ledger_lines as l', 'l.id', '=', 'm.ledger_line_id')
                ->whereNull('m.bank_statement_line_id')->where('m.match_type', 'zero')
                ->where('l.company_id', $bank->company_id)->where('l.account_id', $bank->account_id)
                ->whereBetween('l.date', [$monthStart, $until])->orderByDesc('l.date')->limit(300)
                ->pluck('m.match_group_id')->unique()->values();
            $ledgerOnlyMatched = $ledgerOnlyGroupIds->isEmpty() ? collect() : DB::table('bank_statement_lines_matches as m')
                ->join('ledger_lines as l', 'l.id', '=', 'm.ledger_line_id')
                ->whereNull('m.bank_statement_line_id')->whereIn('m.match_group_id', $ledgerOnlyGroupIds)
                ->where('l.company_id', $bank->company_id)->where('l.account_id', $bank->account_id)
                ->orderByDesc('l.date')
                ->get(['m.id as match_id', 'm.match_group_id', 'l.date', 'l.document', 'l.contact_name', 'l.debit', 'l.credit'])
                ->groupBy('match_group_id')->map(fn ($group) => [
                    'id' => $group->first()->match_id,
                    'match_group_id' => $group->first()->match_group_id,
                    'date' => '—',
                    'description' => 'Movimientos contables conciliados por saldo cero',
                    'amount' => round((float) $group->sum(fn ($line) => (float) $line->debit - (float) $line->credit), 2),
                    'match_type' => 'zero',
                    'document' => $group->pluck('document')->filter()->unique()->implode(', '),
                    'book_date' => $group->pluck('date')->unique()->implode(', '),
                    'contact_name' => $group->pluck('contact_name')->filter()->unique()->implode(', '),
                ])->values();
            $matched = $matched->merge($ledgerOnlyMatched)->values();
        }

        return Inertia::render('Banks/Reconciliation', [
            'tabs' => DashboardController::tabs('bancos', 'Conciliación bancaria'),
            'banks' => $banks->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'account' => $b->account?->code])->values(),
            'bank' => $bank?->id,
            'bankInstructions' => $bankInstructions,
            'until' => $until,
            'summary' => $summary ? [
                ...collect($summary)->except('bank_only', 'book_only')->all(),
                'bank_only' => $summary['bank_only']->map(fn ($l) => [
                    'id' => $l->id, 'date' => $l->date, 'description' => $l->description, 'reference' => trim(($l->reference ?? '').' '.($l->document ?? '')),
                    'branch' => $l->branch, 'amount' => (float) $l->amount,
                    'suggest' => isset($interbankSuggestions[$l->id]) ? 'interbank' : BankReconciler::suggest($l->description, (float) $l->amount),
                    'interbank' => $interbankSuggestions[$l->id] ?? null,
                ])->values(),
                'book_only' => $summary['book_only']->map(fn ($l) => [
                    'id' => $l->id, 'date' => $l->date, 'document' => $l->document, 'contact' => trim(($l->identification ?? '').' '.($l->contact_name ?? '')),
                    'amount' => round((float) $l->debit - (float) $l->credit, 2),
                ])->values(),
            ] : null,
            'matched' => $matched->map(fn ($m) => [...$m, 'amount' => (float) $m['amount']])->values(),
            'statements' => $bank ? DB::table('bank_statements')->where('bank_account_id', $bank->id)->orderByDesc('id')->limit(12)
                ->get(['id', 'file_name', 'format', 'period_from', 'period_to', 'lines_count', 'opening_balance', 'closing_balance', 'ai_diagnostic_id', 'created_at'])
                ->map(fn ($statement) => [
                    ...(array) $statement,
                    'ai_diagnostic_url' => $statement->ai_diagnostic_id
                        ? route('bancos.conciliacion.ai-diagnostics.download', ['diagnostic' => $statement->ai_diagnostic_id])
                        : null,
                    'ai_transactions_excel_url' => $statement->ai_diagnostic_id
                        ? route('bancos.conciliacion.ai-transactions-excel.download', ['diagnostic' => $statement->ai_diagnostic_id])
                        : null,
                ]) : [],
            'concepts' => collect(config('accounting.bank_concepts'))->map(fn ($c, $k) => ['key' => $k, 'label' => $c['label'], 'account' => $c['account']])->values(),
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $isPdf = strtolower(pathinfo((string) $request->input('file_name'), PATHINFO_EXTENSION)) === 'pdf';
        $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'file' => $isPdf ? ['required', 'file', 'max:10240', 'extensions:pdf'] : ['required', 'file', 'max:10240', 'extensions:csv,txt,xlsx,xls,ods,prn'],
            'file_name' => $isPdf ? ['required', 'string', 'max:250', 'regex:/\.pdf$/i'] : ['prohibited'],
            'source_size' => $isPdf ? ['required', 'integer', 'min:1', 'max:'.(10 * 1024 * 1024)] : ['prohibited'],
            'pages' => $isPdf ? ['required', 'array', 'min:1', 'max:'.BankPdfStatementConverter::MAX_PAGES] : ['prohibited'],
            'pages.*' => $isPdf ? ['file', 'mimetypes:image/jpeg', 'max:'.(int) (BankPdfStatementConverter::MAX_PAGE_IMAGE_BYTES / 1024)] : ['prohibited'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'additional_instructions' => ['nullable', 'string', 'max:5000'],
        ], [
            'file.required' => 'Selecciona el archivo del extracto',
            'file.extensions' => 'El archivo debe ser PDF, Excel (xlsx/xls), CSV o TXT',
            'file_name.required' => 'No se recibió el nombre del archivo PDF.',
            'source_size.max' => 'El PDF supera el límite de 10 MB.',
            'pages.max' => 'El PDF supera el máximo de páginas permitido.',
            'pages.*.mimetypes' => 'Las páginas del PDF deben enviarse como imágenes JPEG.',
        ]);
        $file = $request->file('file');
        $pageUploads = $isPdf ? $request->file('pages', []) : [];
        if ($isPdf && array_sum(array_map(static fn ($page) => (int) $page->getSize(), $pageUploads)) > BankPdfStatementConverter::MAX_TOTAL_IMAGE_BYTES) {
            throw ValidationException::withMessages(['file' => 'Las páginas renderizadas superan el límite combinado de 15 MB.']);
        }
        $bank = BankAccount::query()->findOrFail($request->integer('bank_account_id'));
        $fileName = $isPdf ? basename((string) $request->input('file_name')) : $file->getClientOriginalName();
        $path = $file->getRealPath();
        if (! is_string($path)) {
            throw ValidationException::withMessages(['file' => 'No fue posible leer el archivo del extracto.']);
        }
        $pageImages = array_map(static function ($page) {
            $path = $page->getRealPath();
            if (! is_string($path)) {
                throw ValidationException::withMessages(['file' => 'No fue posible leer una página renderizada del PDF.']);
            }

            return ['path' => $path, 'mime' => $page->getMimeType(), 'name' => $page->getClientOriginalName()];
        }, $pageUploads);
        $additionalInstructions = trim((string) $request->input('additional_instructions', ''));
        if ($isPdf) {
            DB::table('app_settings')->updateOrInsert(
                ['company_id' => CurrentCompany::id(), 'key' => "ia/bank/{$bank->id}"],
                [
                    'value' => json_encode($additionalInstructions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
        try {
            $r = $this->reconciler->import(
                $bank,
                $path,
                $fileName,
                $request->integer('year') ?: (int) now()->year,
                $isPdf ? $additionalInstructions : null,
                $pageImages,
            );
        } catch (BankPdfAiDiagnosticException $e) {
            throw ValidationException::withMessages([
                'file' => $e->getMessage(),
                'ai_diagnostic' => route('bancos.conciliacion.ai-diagnostics.download', ['diagnostic' => $e->diagnosticId]),
            ]);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        $msg = "Se importaron {$r['new']} movimientos ({$r['format']})".($r['duplicated'] ? ", {$r['duplicated']} ya estaban importados" : '').". Conciliados automáticamente: {$r['matched']}.";

        return back()->with('success', $msg);
    }

    public function downloadAiDiagnostic(string $diagnostic): StreamedResponse
    {
        abort_unless(Str::isUuid($diagnostic), 404);
        $companyId = CurrentCompany::id();
        abort_unless($companyId !== null && $companyId > 0, 404);

        $path = "bank-statement-ai-diagnostics/{$companyId}/{$diagnostic}.json";
        abort_unless(Storage::disk('local')->exists($path), 404);
        $json = json_decode(Storage::disk('local')->get($path), true);
        $prefix = $this->diagnosticSourceFilePrefix(is_array($json) ? $json : []);

        return Storage::disk('local')->download($path, "{$prefix}_diagnostico-extracto-ia-{$diagnostic}.json", [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    public function downloadAiDiagnosticImage(string $diagnostic, int $page): StreamedResponse
    {
        abort_unless(Str::isUuid($diagnostic), 404);
        abort_unless($page >= 1 && $page <= BankPdfStatementConverter::MAX_PAGES, 404);
        $companyId = CurrentCompany::id();
        abort_unless($companyId !== null && $companyId > 0, 404);

        $basePath = "bank-statement-ai-diagnostics/{$companyId}/{$diagnostic}";
        abort_unless(Storage::disk('local')->exists("{$basePath}.json"), 404);
        $imagePath = "{$basePath}/page-{$page}.jpg";
        abort_unless(Storage::disk('local')->exists($imagePath), 404);

        return Storage::disk('local')->download($imagePath, "diagnostico-extracto-ia-{$diagnostic}-pagina-{$page}.jpg", [
            'Content-Type' => 'image/jpeg',
        ]);
    }

    public function downloadAiTransactionsExcel(string $diagnostic)
    {
        abort_unless(Str::isUuid($diagnostic), 404);
        $companyId = CurrentCompany::id();
        abort_unless($companyId !== null && $companyId > 0, 404);

        $path = "bank-statement-ai-diagnostics/{$companyId}/{$diagnostic}.json";
        abort_unless(Storage::disk('local')->exists($path), 404);

        $json = json_decode(Storage::disk('local')->get($path), true);
        $tsv = is_array($json) ? ($json['converted_tsv'] ?? null) : null;
        abort_unless(is_string($tsv) && $tsv !== '', 404);
        $prefix = $this->diagnosticSourceFilePrefix(is_array($json) ? $json : []);

        $lines = app(BancolombiaStatementParser::class)->parseText($tsv)['lines'];
        $rows = array_map(fn ($line) => [
            $line['date'],
            $line['description'],
            $line['branch'],
            $line['reference'],
            $line['document'],
            $line['amount'],
            $line['balance'],
        ], $lines);

        return ArrayExport::download(
            "{$prefix}_movimientos-extracto-ia-{$diagnostic}.xlsx",
            ['FECHA', 'DESCRIPCION', 'SUCURSAL', 'REFERENCIA', 'DCTO.', 'VALOR', 'SALDO'],
            $rows,
            'Movimientos extracto',
            ['date', 'text', 'text', 'text', 'text', 'money', 'money'],
        );
    }

    private function diagnosticSourceFilePrefix(array $diagnostic): string
    {
        $sourceFile = $diagnostic['source_file'] ?? null;
        $fileName = is_string($sourceFile) ? pathinfo(basename($sourceFile), PATHINFO_FILENAME) : '';
        $prefix = Str::slug($fileName);

        return mb_substr($prefix !== '' ? $prefix : 'extracto', 0, 120);
    }

    public function auto(Request $request): RedirectResponse
    {
        $bank = BankAccount::query()->findOrFail($request->integer('bank_account_id'));
        $range = DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)->selectRaw('min(date) a, max(date) b')->first();
        $n = $range->a ? $this->reconciler->autoMatch($bank, $range->a, $range->b) : 0;

        return back()->with('success', "Conciliados automáticamente: $n movimientos.");
    }

    public function match(Request $request): RedirectResponse
    {
        $request->validate([
            'bank_line_ids' => ['present', 'array'],
            'bank_line_ids.*' => ['required', 'integer', 'distinct', 'exists:bank_statement_lines,id'],
            'ledger_line_ids' => ['present', 'array'],
            'ledger_line_ids.*' => ['required', 'integer', 'distinct', 'exists:ledger_lines,id'],
        ]);

        return $this->run(fn () => $this->reconciler->match($request->input('bank_line_ids'), $request->input('ledger_line_ids')), 'Movimientos conciliados.');
    }

    public function unmatch(Request $request): RedirectResponse
    {
        $request->validate([
            'line_id' => ['nullable', 'integer', 'required_without:match_group_id'],
            'match_group_id' => ['nullable', 'uuid', 'required_without:line_id'],
        ]);

        return $this->run(
            fn () => $this->reconciler->unmatch($request->filled('line_id') ? $request->integer('line_id') : null, $request->input('match_group_id')),
            'Se deshizo el cruce.',
        );
    }

    public function post(Request $request): RedirectResponse
    {
        $request->validate([
            'line_id' => ['required', 'integer'],
            'concept' => ['required', 'string'],
            'account_id' => ['nullable', 'integer'],
            'counterpart_line_id' => ['required_if:concept,interbank', 'prohibited_unless:concept,interbank', 'nullable', 'integer', 'exists:bank_statement_lines,id'],
        ]);
        $isInterbank = $request->input('concept') === 'interbank';
        $name = null;
        $response = $this->run(function () use ($request, &$name, $isInterbank) {
            $name = $isInterbank
                ? $this->reconciler->postInterbank($request->integer('line_id'), $request->integer('counterpart_line_id'), $request->integer('account_id') ?: null)
                : $this->reconciler->post($request->integer('line_id'), $request->input('concept'), $request->integer('account_id') ?: null);
        }, '');

        return $name
            ? back()->with('success', $isInterbank ? "Se contabilizó $name y quedaron conciliados ambos movimientos." : "Se contabilizó $name y quedó conciliado.")
            : $response;
    }

    public function destroy(int $statement): RedirectResponse
    {
        $row = DB::table('bank_statements')->where('id', $statement)->first() ?? abort(404);
        BankAccount::query()->findOrFail($row->bank_account_id);
        DB::table('bank_statements')->where('id', $statement)->delete();

        return back()->with('success', "Se eliminó la importación {$row->file_name}. Los comprobantes contabilizados desde ella se conservan.");
    }

    private function run(callable $fn, string $ok): RedirectResponse
    {
        try {
            $fn();
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['line' => $e->getMessage()]);
        }

        return back()->with('success', $ok);
    }
}

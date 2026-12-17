<?php

namespace App\Console\Commands;

use App\Services\Users\UserMerger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Throwable;

/** Une las cuentas duplicadas de una misma persona. Primero `--plan` (no cambia nada), se revisa el JSON y luego `--aplicar`. */
class UnificarUsuarios extends Command
{
    protected $signature = 'usuarios:unificar
        {--plan : Muestra los grupos a unificar y escribe el plan en storage/app/unificar-plan.json}
        {--grupo=* : Grupo explícito keepId:absorbId[,absorbId...][@correoNuevo]; reemplaza al de cédula con esos ids}
        {--aplicar= : Ruta del plan JSON a aplicar}';

    protected $description = 'Unifica usuarios duplicados (misma cédula o grupos explícitos) en uno solo';

    public function handle(UserMerger $merger): int
    {
        if ($path = $this->option('aplicar')) {
            return $this->aplicar($merger, $path);
        }
        if ($this->option('plan')) {
            return $this->plan($merger);
        }
        $this->error('Indica --plan o --aplicar=ruta.json.');

        return self::FAILURE;
    }

    private function plan(UserMerger $merger): int
    {
        try {
            $plan = $merger->plan(array_map(fn (string $g) => $this->parseGroup($g), $this->option('grupo')));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        foreach ($plan['grupos'] as $n => $grupo) {
            foreach ($grupo['usuarios'] as $u) {
                $queda = $u['id'] === $grupo['keep'];
                $rows[] = [
                    $n + 1, $grupo['origen'] === 'cedula' ? $grupo['identificacion'] : 'explícito', $u['id'],
                    $queda ? 'queda'.($grupo['email'] ? " → {$grupo['email']}" : '') : 'absorbido',
                    $u['activo'] ? 'sí' : 'no', $u['nombre'], $u['correo'],
                    collect($u['empresas'])->map(fn ($e) => $e['empresa'].($e['rol'] !== '' ? " ({$e['rol']})" : '').($e['activa'] ? '' : ' [inactiva]'))->implode('; '),
                    $u['last_login_at'] ?? '—', $u['referencias'],
                ];
            }
        }
        $this->table(['Grupo', 'Cédula', 'Id', 'Acción', 'Activo', 'Nombre', 'Correo', 'Empresas (rol)', 'Último ingreso', 'Referencias'], $rows);

        $path = storage_path('app/unificar-plan.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->info(count($plan['grupos'])." grupo(s). Plan escrito en $path. Revísalo y aplica con --aplicar=$path");

        return self::SUCCESS;
    }

    private function aplicar(UserMerger $merger, string $path): int
    {
        $plan = File::exists($path) ? json_decode(File::get($path), true) : null;
        if (! is_array($plan) || ! isset($plan['grupos'])) {
            $this->error("No se pudo leer el plan $path.");

            return self::FAILURE;
        }
        try {
            $merger->validatePlan($plan);
        } catch (InvalidArgumentException $e) {
            $this->error("Plan inválido, no se aplicó nada: {$e->getMessage()}");

            return self::FAILURE;
        }

        $fallidos = 0;
        foreach ($plan['grupos'] as $n => $grupo) {
            $absorb = array_map('intval', $grupo['absorb']);
            $titulo = 'Grupo '.($n + 1).": queda {$grupo['keep']}, absorbe ".implode(', ', $absorb);
            try {
                $counts = $merger->merge((int) $grupo['keep'], $absorb, $grupo['email'] ?? null);
                $this->info($titulo);
                foreach ($counts as $column => $count) {
                    $this->line("  $column: $count");
                }
            } catch (Throwable $e) {
                $fallidos++;
                $this->error("$titulo — no se aplicó: {$e->getMessage()}");
            }
        }

        if ($fallidos > 0) {
            $this->warn("$fallidos grupo(s) sin aplicar; los demás quedaron unificados.");

            return self::FAILURE;
        }
        $this->info('Listo.');

        return self::SUCCESS;
    }

    /** @return array{keep:int, absorb:list<int>, email:?string} */
    private function parseGroup(string $value): array
    {
        if (! preg_match('/^\s*(\d+):(\d+(?:\s*,\s*\d+)*)(?:@(.+))?\s*$/', $value, $m)) {
            throw new InvalidArgumentException("Grupo inválido «{$value}». Formato: keepId:absorbId[,absorbId...][@correoNuevo]");
        }

        return [
            'keep' => (int) $m[1],
            'absorb' => array_map('intval', preg_split('/\s*,\s*/', $m[2])),
            'email' => isset($m[3]) && $m[3] !== '' ? trim($m[3]) : null,
        ];
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\Backup\BackupImporter;
use App\Services\Backup\CompanyBackupImporter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class CompanyLogoutAfterRestore extends LogoutAfterRestore
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->hasSession()) {
            $companyId = (int) $request->user()->company_id;
            $globalEpoch = (int) Cache::get(BackupImporter::epochKey(), 0);
            $companyEpoch = $companyId > 0 ? (int) Cache::get(CompanyBackupImporter::companyEpochKey($companyId), 0) : 0;
            $seenGlobalEpoch = $request->session()->get('restore_epoch_global', $request->session()->get('restore_epoch'));
            $seenCompanyEpoch = $request->session()->get('restore_epoch_company_'.$companyId);
            if ($seenGlobalEpoch === null || $seenGlobalEpoch > $globalEpoch) {
                $request->session()->put('restore_epoch_global', $globalEpoch);
            } elseif ($seenGlobalEpoch < $globalEpoch) {
                return $this->logout($request);
            }
            if ($seenCompanyEpoch === null || $seenCompanyEpoch > $companyEpoch) {
                $request->session()->put('restore_epoch_company_'.$companyId, $companyEpoch);
            } elseif ($seenCompanyEpoch < $companyEpoch) {
                return $this->logout($request);
            }
        }

        return $next($request);
    }

    private function logout(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with('error', 'Se restauró una copia de seguridad. Vuelve a ingresar.');
    }
}

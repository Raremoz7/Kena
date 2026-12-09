<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Entrar como" organizador: o super admin abre o painel da organização como
 * o organizador dela. A entrada é uma ação do Alkio (ver
 * App\Support\Platform\OrganizationAdmin::impersonate). Fica um aviso fixo
 * no painel e entrada/saída ficam no registro (platform_audit_logs). As ações feitas lá aparecem como do
 * organizador: o registro diz quem estava de fato no controle e quando.
 */
class ImpersonationController extends Controller
{
    public const SESSION_KEY = 'impersonator';

    /** Sai do painel do organizador e volta para o Alkio. */
    public function stop(Request $request): RedirectResponse
    {
        $data = $request->session()->pull(self::SESSION_KEY);
        abort_unless(is_array($data), 404);

        Auth::guard('painel')->logout();
        $admin = PlatformAdmin::query()->whereKey((int) ($data['admin_id'] ?? 0))->first();
        $organizationId = isset($data['organization_id']) ? (int) $data['organization_id'] : null;
        PlatformAuditLog::record($admin, 'impersonate.stop', $organizationId);

        return redirect('/alkio/x/organizacoes');
    }
}

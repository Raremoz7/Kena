<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Models\AsaasAccount;
use App\Models\Organization;
use App\Rules\ValidCpfOrCnpj;
use App\Services\Payments\AsaasSubaccountService;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Conta de pagamento (Asaas) do organizador no painel: abre a subconta e mostra
 * o status de aprovação. Só existe com KENA_ASAAS_ENABLED ligado (senão 404) e
 * nunca para a organização principal, que vende pelo Mercado Pago.
 */
class AsaasAccountController extends Controller
{
    public function __construct(private readonly AsaasSubaccountService $service) {}

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->organization();
        if ($blocked = $this->blocked($request)) {
            return $blocked;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'cpf_cnpj' => ['required', new ValidCpfOrCnpj],
            'company_type' => ['nullable', Rule::requiredIf(ValidCpfOrCnpj::isCnpj((string) $request->input('cpf_cnpj'))), Rule::in(['MEI', 'LIMITED', 'INDIVIDUAL', 'ASSOCIATION'])],
            'birth_date' => ['nullable', Rule::requiredIf(! ValidCpfOrCnpj::isCnpj((string) $request->input('cpf_cnpj'))), 'date', 'before:today'],
            'mobile_phone' => ['required', 'regex:/^\D*(\d\D*){10,11}$/'],
            'income_value' => ['required', 'numeric', 'min:1', 'max:100000000'],
            'postal_code' => ['required', 'regex:/^\D*(\d\D*){8}$/'],
            'address' => ['required', 'string', 'max:120'],
            'address_number' => ['required', 'string', 'max:20'],
            'complement' => ['nullable', 'string', 'max:80'],
            'province' => ['required', 'string', 'max:80'],
        ], [
            'mobile_phone.regex' => 'Informe o celular com DDD.',
            'postal_code.regex' => 'Informe o CEP com 8 dígitos.',
            'company_type.required' => 'Escolha o tipo da empresa.',
            'birth_date.required' => 'Informe a data de nascimento.',
        ]);

        $isCnpj = ValidCpfOrCnpj::isCnpj($data['cpf_cnpj']);

        try {
            $this->service->create($organization, array_filter([
                'name' => $data['name'],
                'email' => $data['email'],
                'cpfCnpj' => preg_replace('/\D/', '', $data['cpf_cnpj']),
                'companyType' => $isCnpj ? $data['company_type'] : null,
                'birthDate' => $isCnpj ? null : $data['birth_date'],
                'mobilePhone' => preg_replace('/\D/', '', $data['mobile_phone']),
                'incomeValue' => (float) $data['income_value'],
                'postalCode' => preg_replace('/\D/', '', $data['postal_code']),
                'address' => $data['address'],
                'addressNumber' => $data['address_number'],
                'complement' => $data['complement'] ?? null,
                'province' => $data['province'],
            ], fn ($v) => $v !== null && $v !== ''));
        } catch (PaymentException $e) {
            return $this->back('error', $e->getMessage());
        }

        return $this->back('success', 'Conta de pagamento criada. O Asaas vai pedir seus documentos por e-mail; depois da aprovação você já pode vender.');
    }

    /** Consulta de novo o status de aprovação no Asaas. */
    public function refresh(Request $request): RedirectResponse
    {
        $this->organization();
        if ($blocked = $this->blocked($request)) {
            return $blocked;
        }

        $account = AsaasAccount::forOrganization();
        if ($account === null) {
            return $this->back('error', 'Você ainda não criou a conta de pagamento.');
        }

        $account = $this->service->refreshStatus($account);
        if ($account->checkout_branding_status !== 'APPROVED') {
            $this->service->applyBranding($account);
        }

        return $this->back('success', 'Status atualizado.');
    }

    /** 404 com o Asaas desligado; 404 também para a organização principal (segue no Mercado Pago). */
    private function organization(): Organization
    {
        abort_unless(AsaasSubaccountService::enabled(), 404);
        $id = CurrentOrganization::id() ?? Organization::DEFAULT_ID;
        abort_if($id === Organization::DEFAULT_ID, 404);

        return Organization::query()->findOrFail($id);
    }

    /** Super admin no "entrar como" não abre conta de pagamento pelo organizador. */
    private function blocked(Request $request): ?RedirectResponse
    {
        return $request->session()->has(ImpersonationController::SESSION_KEY)
            ? $this->back('error', 'No "entrar como" não dá para criar a conta de pagamento: só o organizador pode fazer isso.')
            : null;
    }

    private function back(string $type, string $message): RedirectResponse
    {
        return redirect()->route('admin.settings')->with('asaas', ['type' => $type, 'message' => $message]);
    }
}

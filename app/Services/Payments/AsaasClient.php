<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\AsaasAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP do Asaas (API v3). Cada instância fala com UMA conta: a conta-pai
 * da Somo (cria subcontas) ou a subconta de um organizador (cobranças, status).
 * A chave nunca entra em log nem em mensagem de erro.
 */
class AsaasClient
{
    public function __construct(private readonly ?string $apiKey) {}

    /** Conta-pai da plataforma: cria subcontas. */
    public static function parent(): self
    {
        return new self(config('kena.asaas.api_key'));
    }

    /** Subconta de um organizador. */
    public static function forAccount(AsaasAccount $account): self
    {
        return new self($account->api_key);
    }

    /**
     * @param  array<string, scalar>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send(fn (PendingRequest $r) => $r->get($path, $query), 'GET', $path);
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->send(fn (PendingRequest $r) => $r->delete($path), 'DELETE', $path);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->send(fn (PendingRequest $r) => $r->post($path, $body), 'POST', $path);
    }

    /**
     * Formulário com arquivo (ex.: logo da fatura).
     *
     * @param  array<string, scalar>  $fields
     * @return array<string, mixed>
     */
    public function postWithFile(string $path, array $fields, string $fileField, string $filePath): array
    {
        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            throw new PaymentException('Arquivo para envio ao Asaas não encontrado.');
        }

        return $this->send(function (PendingRequest $r) use ($path, $fields, $fileField, $filePath, $contents) {
            $r = $r->attach($fileField, $contents, basename($filePath));
            foreach ($fields as $name => $value) {
                $r = $r->attach($name, (string) $value);
            }

            return $r->post($path);
        }, 'POST', $path);
    }

    private function client(): PendingRequest
    {
        if (blank($this->apiKey)) {
            throw new PaymentException('A chave do Asaas não está configurada no servidor.');
        }

        // O Asaas exige User-Agent nas chamadas.
        return Http::baseUrl((string) config('kena.asaas.base_url'))
            ->withHeaders(['access_token' => $this->apiKey, 'User-Agent' => 'Kena'])
            ->acceptJson()
            ->timeout(20);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(callable $call, string $method, string $path): array
    {
        try {
            $response = $call($this->client());
        } catch (PaymentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('Asaas: falha de rede', ['rota' => "$method $path", 'erro' => $e->getMessage()]);
            throw new PaymentException('Não foi possível falar com o Asaas agora. Tente de novo em instantes.');
        }

        if ($response->failed()) {
            // Só o código e a descrição de erro do Asaas: nunca o corpo da resposta inteiro (pode ter a apiKey).
            $error = $response->json('errors.0');
            Log::warning('Asaas: resposta com erro', [
                'rota' => "$method $path",
                'status' => $response->status(),
                'codigo' => is_array($error) ? ($error['code'] ?? null) : null,
            ]);
            $message = is_array($error) && filled($error['description'] ?? null)
                ? (string) $error['description']
                : 'O Asaas recusou a solicitação ('.$response->status().').';
            throw new PaymentException($message);
        }

        /** @var array<string, mixed> $data */
        $data = $response->json() ?? [];

        return $data;
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WhatsappService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Webhook da WhatsApp Cloud API (demanda C1) — sem middleware auth:sanctum,
 * é a Meta quem chama. GET verifica o endpoint na configuração do app;
 * POST recebe as mensagens/status de fato.
 */
class WebhookWhatsappController extends Controller
{
    /** Verificação do endpoint (feita uma vez, ao configurar o webhook no painel Meta). */
    public function verificar(Request $request): Response
    {
        $modo = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $desafio = $request->query('hub_challenge');

        if ($modo === 'subscribe' && $token === config('whatsapp.webhook_verify_token')) {
            return response($desafio, 200);
        }

        return response('Token de verificação inválido.', 403);
    }

    public function receber(Request $request, WhatsappService $whatsapp): Response
    {
        if (! $this->assinaturaValida($request)) {
            Log::warning('Webhook WhatsApp recusado: assinatura inválida.');

            return response('Assinatura inválida.', 403);
        }

        $entradas = $request->input('entry', []);

        foreach ($entradas as $entrada) {
            foreach ($entrada['changes'] ?? [] as $mudanca) {
                $valor = $mudanca['value'] ?? [];

                foreach ($valor['messages'] ?? [] as $mensagem) {
                    $contato = collect($valor['contacts'] ?? [])->first() ?? [];
                    $whatsapp->processarMensagemRecebida($mensagem, $contato);
                }

                foreach ($valor['statuses'] ?? [] as $status) {
                    $whatsapp->processarAtualizacaoStatus($status);
                }
            }
        }

        return response('ok', 200);
    }

    /** Confere se a chamada veio da Meta: HMAC-SHA256 do corpo bruto com a chave secreta do app. */
    private function assinaturaValida(Request $request): bool
    {
        $segredo = config('whatsapp.app_secret');
        $assinatura = (string) $request->header('X-Hub-Signature-256');

        if (! $segredo || ! str_starts_with($assinatura, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $segredo), $assinatura);
    }
}

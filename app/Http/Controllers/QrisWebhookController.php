<?php

namespace App\Http\Controllers;

use App\Models\QrisWebhookLog;
use App\Services\Qris\QrisWebhookService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class QrisWebhookController extends Controller
{
    /**
     * Handle incoming QRIS Payment Gateway webhook notifications with HMAC verification and idempotency.
     */
    public function handle(Request $request, QrisWebhookService $webhookService): JsonResponse
    {
        $signature = (string) ($request->header('X-Signature') ?: $request->header('X-Callback-Token') ?: '');
        $rawPayload = $request->getContent();

        if ($signature === '' || ! $webhookService->verifySignature($signature, $rawPayload)) {
            Log::warning('QRIS Webhook rejected: invalid or missing signature.', [
                'ip' => $request->ip(),
            ]);

            $payload = $request->all();
            QrisWebhookLog::create([
                'provider' => (string) ($payload['provider'] ?? config('services.qris.driver', 'mock')),
                'event_id' => 'REJECTED-'.($payload['event_id'] ?? 'NONE').'-'.Str::uuid(),
                'reference_id' => $payload['reference_id'] ?? null,
                'event_type' => $payload['event_type'] ?? 'qris.payment',
                'signature' => $signature ?: null,
                'payload' => $payload ?: ['raw' => $rawPayload],
                'status' => 'rejected_signature',
                'error_message' => 'Signature webhook QRIS tidak valid.',
                'processed_at' => now(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Signature webhook QRIS tidak valid.',
            ], 401);
        }

        try {
            $result = $webhookService->processWebhookPayload($request->all(), $signature);

            return response()->json([
                'status' => 'success',
                'result' => $result,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('QRIS Webhook processing error: '.$e->getMessage(), ['exception' => $e]);

            return response()->json([
                'status' => 'error',
                'message' => 'Internal server error processing QRIS webhook.',
            ], 500);
        }
    }
}

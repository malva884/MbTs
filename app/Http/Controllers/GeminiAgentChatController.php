<?php

namespace App\Http\Controllers;

use App\Services\GeminiAgentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GeminiAgentChatController extends Controller
{
    protected GeminiAgentService $agentService;

    public function __construct(GeminiAgentService $agentService)
    {
        $this->agentService = $agentService;
    }

    /**
     * Accesso alla chat AI consentito solo a chi ha il permesso ai.chat
     * (ai.chat.admin = manage, ai.chat.read = uso) o ruolo super admin.
     */
    private function checkAccess(): void
    {
        $user = Auth::user();
        // getAllPermissions() non solleva eccezioni se il permesso non esiste ancora a DB
        $names = $user ? $user->getAllPermissions()->pluck('name') : collect();
        $allowed = $user && (
            $user->role === 'super admin'
            || $names->contains('ai.chat.admin')
            || $names->contains('ai.chat.read')
        );

        if (!$allowed) {
            abort(403, 'Accesso alla chat AI non autorizzato: permesso ai.chat richiesto.');
        }
    }

    /**
     * Endpoint chat standard (JSON):
     * Restituisce la risposta finale e l'elenco di tutti i passaggi / tool invocati.
     */
    public function message(Request $request): JsonResponse
    {
        $this->checkAccess();

        $request->validate([
            'message' => 'required|string',
            'history' => 'nullable|array',
        ]);

        $message = trim($request->input('message'));
        $history = $request->input('history', []);

        // Assicurati che l'ultimo messaggio sia aggiunto alla history
        $contents = [];
        foreach ($history as $item) {
            $role = ($item['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $text = $item['text'] ?? $item['content'] ?? '';
            if (!empty($text)) {
                $contents[] = [
                    'role' => $role,
                    'parts' => [['text' => $text]],
                ];
            }
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $message]],
        ];

        $result = $this->agentService->chatWithAgent($contents);

        return response()->json([
            'reply' => $result['reply'],
            'steps' => $result['steps'],
        ]);
    }

    /**
     * Endpoint con Server-Sent Events (SSE) per streaming degli step in tempo reale
     * (proprio come in Windsurf quando vedi "Executing tool...").
     */
    public function stream(Request $request): StreamedResponse
    {
        $this->checkAccess();

        $message = trim((string) $request->input('message', ''));
        $historyRaw = $request->input('history', '[]');
        if (is_array($historyRaw)) {
            $history = $historyRaw;
        } else {
            $decoded = json_decode((string) $historyRaw, true);
            $history = is_array($decoded) ? $decoded : [];
        }

        $contents = [];
        foreach ($history as $item) {
            $role = ($item['role'] ?? 'user') === 'user' ? 'user' : 'model';
            $text = $item['text'] ?? $item['content'] ?? '';
            if (!empty($text)) {
                $contents[] = [
                    'role' => $role,
                    'parts' => [['text' => $text]],
                ];
            }
        }

        if (!empty($message)) {
            $contents[] = [
                'role' => 'user',
                'parts' => [['text' => $message]],
            ];
        }

        return response()->stream(function () use ($contents) {
            // Disattiva output buffering
            if (ob_get_level() > 0) {
                ob_end_clean();
            }

            $sendEvent = function (string $event, array $data) {
                echo "event: {$event}\n";
                echo "data: " . json_encode($data) . "\n\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };

            $result = $this->agentService->chatWithAgent($contents, function (string $type, array $data) use ($sendEvent) {
                $sendEvent($type, $data);
            });

            $sendEvent('done', [
                'reply' => $result['reply'],
                'steps' => $result['steps'],
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}

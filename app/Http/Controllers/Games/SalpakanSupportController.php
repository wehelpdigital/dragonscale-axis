<?php

namespace App\Http\Controllers\Games;

use App\Models\GamePlayer;
use App\Services\Games\SalpakanApiClient;
use App\Services\Games\SalpakanApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Games > Salpakan Generals > Support: the requests players send from the game
 * (Settings > Help & support, or the login screen when they can't sign in),
 * read and answered here.
 *
 * Unlike the other Salpakan pages nothing here is synced: every list, request,
 * answer and status change goes straight to the game server
 * (/api/axis/v1/support). The game shows an answer in the player's support
 * sheet, rings their bell and emails it (guests get email only).
 */
class SalpakanSupportController extends SalpakanController
{
    /** The game's categories and what the page calls them. */
    public const CATEGORIES = [
        'account' => 'Account',
        'purchase' => 'Purchase',
        'bug' => 'Bug',
        'gameplay' => 'Gameplay',
        'player' => 'Reporting a player',
        'idea' => 'Idea',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'open' => 'Open',
        'answered' => 'Answered',
        'closed' => 'Closed',
    ];

    /** The list's tabs: waiting (the player wrote last), each status, and all. */
    public const VIEWS = ['waiting', 'open', 'answered', 'closed', 'all'];

    /** The longest answer the game takes. */
    public const MESSAGE_MAX = 4000;

    private const PER_PAGE = 25;

    public function index(Request $request, SalpakanApiClient $api)
    {
        $openId = (int) $request->query('id');

        return view('games.salpakan.support', [
            'gameName' => $this->gameName(),
            'categories' => self::CATEGORIES,
            'tokenSet' => $api->isConfigured(),
            'teamName' => $this->firstName($request),
            'openId' => $openId > 0 ? $openId : null,
            'messageMax' => self::MESSAGE_MAX,
        ]);
    }

    /**
     * A page of requests, newest activity first, with the counts for the tabs.
     *
     *   view       waiting (default) | open | answered | closed | all
     *   category   one of CATEGORIES
     *   search     subject, username, email, name or the request's number
     *   page       from 1
     */
    public function data(Request $request, SalpakanApiClient $api): JsonResponse
    {
        $view = in_array($this->text($request, 'view'), self::VIEWS, true) ? $this->text($request, 'view') : 'waiting';
        $category = $this->text($request, 'category');
        $filters = ($view === 'waiting' ? ['status' => 'all', 'awaiting' => true] : ['status' => $view]) + [
            'category' => array_key_exists($category, self::CATEGORIES) ? $category : null,
            'search' => mb_substr(trim($this->text($request, 'search')), 0, 100),
        ];
        $page = max(1, (int) $request->input('page', 1));

        return $this->answer(function () use ($api, $filters, $page) {
            $list = $api->supportTickets($filters, $page, self::PER_PAGE);

            return [
                'success' => true,
                'data' => array_map(fn (array $row) => $this->labelled($row), $list['data']),
                'meta' => $list['meta'],
                'counts' => $list['counts'],
            ];
        }, 'The support requests could not be loaded');
    }

    /** One request: the conversation, the player and a link to their page in AXIS. ?id= */
    public function show(Request $request, SalpakanApiClient $api): JsonResponse
    {
        $id = (int) $request->query('id');
        if ($id < 1) {
            return response()->json(['success' => false, 'message' => 'Which request? The number is missing.'], 404);
        }

        return $this->answer(fn () => [
            'success' => true,
            'data' => $this->detailed($api->supportTicket($id)),
        ], 'The request could not be loaded');
    }

    /** Answer a request: id, message, team_name (the name the player sees). */
    public function reply(Request $request, SalpakanApiClient $api): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'message' => 'required|string|max:' . self::MESSAGE_MAX,
            'team_name' => 'nullable|string|max:60',
        ], [
            'id.*' => 'Which request? The number is missing.',
            'message.required' => 'Write the answer first.',
            'message.max' => 'The answer can be at most ' . number_format(self::MESSAGE_MAX) . ' characters.',
            'team_name.max' => 'The name can be at most 60 characters.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $id = (int) $request->input('id');
        $message = trim((string) $request->input('message'));
        $teamName = trim((string) $request->input('team_name')) ?: null;

        return $this->answer(function () use ($api, $id, $message, $teamName) {
            $result = $api->replySupport($id, $message, $teamName);
            $mailConfigured = $result['emailed'] ? true : $this->mailConfigured($api);
            [$level, $said] = $this->replyOutcome($result, $mailConfigured);

            return [
                'success' => true,
                'level' => $level,
                'message' => $said,
                'emailed' => $result['emailed'],
                'notifiedInGame' => $result['notified_in_game'],
                'mailConfigured' => $mailConfigured,
                'data' => $this->detailed($result['data']),
            ];
        }, 'The answer could not be sent');
    }

    /** Close, reopen (open) or mark a request answered: id, status. */
    public function status(Request $request, SalpakanApiClient $api): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'status' => 'required|string|in:' . implode(',', array_keys(self::STATUSES)),
        ], [
            'id.*' => 'Which request? The number is missing.',
            'status.*' => 'Choose open, answered or closed.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $status = (string) $request->input('status');

        return $this->answer(fn () => [
            'success' => true,
            'message' => ['open' => 'Reopened.', 'answered' => 'Marked as answered.', 'closed' => 'Closed.'][$status],
            'data' => $this->detailed($api->setSupportStatus((int) $request->input('id'), $status)),
        ], 'The status could not be changed');
    }

    /**
     * Close several requests at once: the ones ticked on the list, or the one
     * whose Close was pressed on its row. Each goes to the game on its own
     * (PUT /support/{id}, as the request's own Close does); one the game no
     * longer has is said and skipped, and when the game can't be reached the
     * rest are not tried. Sending an answer opens a closed request again.
     */
    public function close(Request $request, SalpakanApiClient $api): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer|min:1',
        ], [
            'ids.required' => 'Tick the requests to close first.',
            'ids.array' => 'Tick the requests to close first.',
            'ids.min' => 'Tick the requests to close first.',
            'ids.max' => 'Close at most 50 requests at a time.',
            'ids.*' => 'Which request? A number is missing.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->input('ids'))));
        $closed = [];
        $missing = [];
        $refused = [];
        foreach ($ids as $id) {
            try {
                $api->setSupportStatus($id, 'closed');
                $closed[] = $id;
            } catch (SalpakanApiException $e) {
                Log::warning('[Games] Salpakan support close #' . $id . ': ' . $e->getMessage());
                if ($e->status === 404) {
                    $missing[] = $id;
                } elseif ($e->status === 422) {
                    $refused[$id] = $e->getMessage();
                } else {
                    $message = 'The game could not be reached: ' . $e->getMessage();

                    return response()->json(['success' => false, 'message' => $closed
                        ? $this->closedSentence($closed) . ' The rest were not closed. ' . $message
                        : 'Nothing was closed. ' . $message, 'data' => ['closed' => $closed]], $closed ? 200 : 502);
                }
            } catch (\Throwable $e) {
                Log::error('[Games] Salpakan support close failed: ' . $e->getMessage());

                return response()->json(['success' => false, 'message' => ($closed ? $this->closedSentence($closed) . ' The rest were not closed.' : 'Nothing was closed.')
                    . ' The game could not be reached.', 'error' => $e->getMessage(), 'data' => ['closed' => $closed]], $closed ? 200 : 500);
            }
        }

        $notes = [];
        if ($missing) {
            $notes[] = (count($missing) === 1 ? 'Request #' . $missing[0] . " wasn't found" : count($missing) . " requests weren't found")
                . ' (deleted along with the player\'s account?).';
        }
        foreach ($refused as $id => $why) {
            $notes[] = 'The game did not close #' . $id . ': ' . $why;
        }

        if (! $closed) {
            return response()->json(['success' => false, 'message' => 'Nothing was closed. ' . implode(' ', $notes)], $refused ? 422 : 404);
        }

        return response()->json(['success' => true, 'message' => trim($this->closedSentence($closed) . ' ' . implode(' ', $notes)),
            'data' => ['closed' => $closed, 'missing' => $missing, 'refused' => array_keys($refused)]]);
    }

    private function closedSentence(array $closed): string
    {
        return count($closed) === 1 ? 'Request #' . $closed[0] . ' is closed.' : count($closed) . ' requests are closed.';
    }

    /**
     * Run a call to the game and answer with what it gives back, or with what
     * went wrong: 404 for a request that isn't there, 422 for what the game
     * refused, 502 when it couldn't be reached or the token is missing.
     */
    private function answer(callable $work, string $failed): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (SalpakanApiException $e) {
            Log::warning('[Games] Salpakan support: ' . $e->getMessage());

            if ($e->status === 404) {
                return response()->json(['success' => false, 'message' => "That request wasn't found. It may have been deleted along with the player's account."], 404);
            }
            if ($e->status === 422) {
                return response()->json(['success' => false, 'message' => 'The game did not accept that: ' . $e->getMessage(), 'errors' => $e->errors], 422);
            }

            return response()->json(['success' => false, 'message' => $failed . ': ' . $e->getMessage()], 502);
        } catch (\Throwable $e) {
            Log::error('[Games] Salpakan support failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => $failed . '.', 'error' => $e->getMessage()], 500);
        }
    }

    /** What to tell the admin after an answer went: [toast level, sentence]. */
    private function replyOutcome(array $result, ?bool $mailConfigured): array
    {
        $inGame = $result['notified_in_game'];

        if ($result['emailed']) {
            return ['success', $inGame ? 'Sent. The player sees it in the game and by email.' : 'Sent by email.'];
        }

        $why = match (true) {
            trim((string) ($result['data']['email'] ?? '')) === '' => "there's no email address to send it to",
            $mailConfigured === false => "email isn't set up on the game server yet",
            $mailConfigured === true => "the game server couldn't send the email",
            default => null,
        };

        if ($inGame) {
            return ['success', 'Sent and shown in the game. Not emailed' . ($why ? ': ' . $why : '') . '.'];
        }

        return ['warning', "Saved, but the guest hasn't got it: guests only get answers by email" . ($why ? ', and ' . $why : '') . '.'];
    }

    /** Whether the game emails answers; null when the game couldn't say. */
    private function mailConfigured(SalpakanApiClient $api): ?bool
    {
        try {
            return $api->supportSummary()['mail_configured'];
        } catch (\Throwable $e) {
            Log::warning('[Games] Salpakan support summary failed: ' . $e->getMessage());

            return null;
        }
    }

    /** A list row with its labels. */
    private function labelled(array $row): array
    {
        return $row + [
            'categoryLabel' => self::CATEGORIES[$row['category'] ?? ''] ?? ucfirst((string) ($row['category'] ?? '')),
            'statusLabel' => self::STATUSES[$row['status'] ?? ''] ?? ucfirst((string) ($row['status'] ?? '')),
            'platformLabel' => $this->platformLabel($row['platform'] ?? null),
        ];
    }

    /** A whole request with its labels and the player's page in AXIS (null for guests and players not synced yet). */
    private function detailed(array $ticket): array
    {
        $player = is_array($ticket['player'] ?? null) ? $ticket['player'] : null;
        if ($player !== null) {
            $player['lastPlatformLabel'] = $this->platformLabel($player['last_platform'] ?? null);
        }

        return array_merge($this->labelled($ticket), [
            'messages' => array_values(is_array($ticket['messages'] ?? null) ? $ticket['messages'] : []),
            'player' => $player,
            'playerUrl' => $this->playerUrl($ticket['player_id'] ?? null),
        ]);
    }

    private function playerUrl($remoteId): ?string
    {
        if (! is_numeric($remoteId) || (int) $remoteId < 1) {
            return null;
        }
        try {
            $rowId = GamePlayer::forGame(self::GAME)->active()->where('remotePlayerId', (int) $remoteId)->value('id');
        } catch (\Throwable $e) {
            Log::warning('[Games] Salpakan support: could not look up player ' . $remoteId . ': ' . $e->getMessage());

            return null;
        }

        return $rowId ? route('games-salpakan-players.show', ['id' => $rowId]) : null;
    }

    private function platformLabel($platform): ?string
    {
        if (! is_string($platform) || $platform === '') {
            return null;
        }

        return GamePlayer::PLATFORMS[$platform] ?? ucfirst($platform);
    }

    /** The signed-in admin's first name: what the player sees under an answer unless changed. */
    private function firstName(Request $request): string
    {
        $name = trim((string) ($request->user()->name ?? ''));

        return $name === '' ? '' : mb_substr(preg_split('/\s+/u', $name)[0], 0, 60);
    }

    /** A query or form value as a string ('' when missing or not text). */
    private function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}

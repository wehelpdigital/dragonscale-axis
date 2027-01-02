<?php

namespace App\Services\FbComments;

use App\Models\FbcComment;
use App\Models\FbcSetting;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioVoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The AI's part of the Comments manager (2026-12-29):
 *  - draftFor(): a reply in easy Taglish, in the admin's own way of answering (StudioVoice::commentBlock:
 *    the replies they approved in their own words, how they write their posts), written after reading
 *    the post the comment is on, the comments around it and the comment itself. It waits for the
 *    admin's OK; the AI may also advise skipping a comment (spam, a bot, nothing to answer), and the
 *    admin decides.
 *  - readPageFor(): when the extension could not pick the comments out of the Comments manager page,
 *    the AI reads them from the page's words.
 */
final class FbcAi
{
    public const TRIES = 3;

    /** Writes the reply for one comment; true when it did. */
    public static function draftFor(FbcComment $c, Carbon $now): bool
    {
        if (! StudioText::available()) {
            if ($c->lastError === null) {
                $c->forceFill(['lastError' => 'The AI has no key: add one in Studio > Settings > AI, or write the reply yourself.'])->save();
            }

            return false;
        }
        $uid = (int) $c->usersId;
        $cfg = FbComments::settings($uid);
        try {
            $answer = FbcPace::object(StudioText::complete(self::system($cfg, $uid), self::prompt($c), 900, 0.7, [], 60, 'low'));
            // approved, skipped or written by you while the AI was writing: yours stays
            $fresh = $c->fresh();
            if (! $fresh || $fresh->status !== 'drafting') {
                return false;
            }
            $c = $fresh;
            $reply = trim((string) ($answer['reply'] ?? ''));
            if ($answer === null || ($reply === '' && empty($answer['skip']))) {
                throw new \RuntimeException('The AI\'s answer could not be read.');
            }
            $reply = StudioVoice::tidy(trim($reply, " \t\n\r\0\x0B\"“”"));
            $c->forceFill([
                'status' => 'review', 'draft' => $reply !== '' ? mb_substr($reply, 0, 2000) : null, 'aiSkip' => ! empty($answer['skip']),
                'aiWhy' => mb_substr(trim((string) ($answer['why'] ?? '')), 0, 400) ?: null, 'draftedAt' => $now, 'draftTries' => min(255, $c->draftTries + 1), 'lastError' => null,
            ])->save();
            FbComments::forgetCount($uid);

            return true;
        } catch (\Throwable $e) {
            $fresh = $c->fresh();
            if (! $fresh || $fresh->status !== 'drafting') {
                return false;
            }
            $c = $fresh;
            $tries = min(255, $c->draftTries + 1);
            $said = StudioErrors::say($e, 'The AI could not be reached.');
            $fill = ['draftTries' => $tries, 'lastError' => mb_substr('The AI could not write a reply: ' . $said, 0, 500)];
            if ($tries >= self::TRIES) {
                // the admin writes it: To approve with no words
                $fill['status'] = 'review';
                $fill['lastError'] = mb_substr('The AI could not write a reply (' . $said . '). Write your own, or press Write again.', 0, 500);
                FbComments::forgetCount($uid);
            }
            $c->forceFill($fill)->save();
            Log::warning('Comments manager: the AI could not write a reply', ['comment' => $c->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public static function system(array $cfg, int $uid): string
    {
        $about = trim((string) $cfg['about']);

        return 'You write the replies a person posts under the comments people leave on their own Facebook posts. You write AS them, in the first person: never say you are an AI, an assistant or a page admin.'
            . "\nRead the post first, then the comments around it, then the comment to answer, so the reply fits what the post said and what the person said."
            . "\nTHE WAY THEY TALK: easy Taglish, the way Filipinos text and comment: English carries most of the sentence, everyday Filipino words carry the warmth (lang, naman, kasi, po, talaga, salamat, sige). Never deep or formal Tagalog. If the comment is fully in English, answer mostly in English; if it is in Filipino or Bisaya, lean more Filipino."
            . "\n- Short like a real comment: usually one or two sentences, never longer than the comment deserves. One line for a simple thanks or emoji comment."
            . "\n- Warm, humble, a little funny; talk to the person (their first name now and then, not every time). Answer the actual words: a question gets a real, short answer; a compliment gets thanks; a story gets a reaction to it."
            . "\n- If they ask something the post does not answer (a price, a schedule, an address, something personal), never make it up: ask them to send a message, or say you will share it soon."
            . "\n- A complaint or a hard question: calm, kind, no arguing; offer to talk in a message."
            . "\n- At most one emoji, and none when it does not fit. No hashtags, no links, no \"DM me\" spam, no sales pitch, no em dashes."
            . "\n- Never invent facts, results, customers, numbers, dates or promises. Never copy the post's words back. Never repeat another reply word for word."
            . "\nSKIP: set \"skip\" to true (and still write a short reply in case they want one) when the comment is spam, a scam, a bot, a link or ad for something else, hateful, or needs no answer from them (two people talking to each other, a tag of a friend with nothing else)."
            . ($about !== '' ? "\nWHO THEY ARE AND WHAT TO KNOW (from them):\n" . mb_substr($about, 0, 2000) : '')
            . StudioVoice::commentBlock($uid)
            . "\nAnswer with JSON only, no other words: {\"reply\": \"the reply\", \"skip\": false, \"why\": \"a few words on what you answered, or why to skip\"}.";
    }

    public static function prompt(FbcComment $c): string
    {
        $post = trim((string) $c->postText);
        $out = 'THE POST' . ($c->postAuthor ? ' (by ' . $c->postAuthor . ')' : '') . ":\n" . ($post !== '' ? mb_substr($post, 0, 4000) : '(its words could not be read: answer from the comment alone, and keep it general)');
        $around = [];
        foreach (array_slice((array) ($c->thread ?? []), 0, 25) as $x) {
            if (! is_array($x) || trim((string) ($x['text'] ?? '')) === '') {
                continue;
            }
            if ($c->fbCommentId && ($x['id'] ?? null) === $c->fbCommentId) {
                continue;
            }
            $around[] = '- ' . (! empty($x['mine']) ? 'YOU (the owner)' : (trim((string) ($x['name'] ?? '')) ?: 'Someone')) . (! empty($x['reply']) ? ' (a reply)' : '') . ': ' . mb_substr((string) $x['text'], 0, 400);
        }
        if ($around) {
            $out .= "\n\nOTHER COMMENTS ON IT (for the feel of the talk; do not answer them):\n" . implode("\n", $around);
        }
        $out .= "\n\nTHE COMMENT TO ANSWER, by " . ($c->authorName ?: 'someone') . ($c->whenText ? ' (' . $c->whenText . ')' : '') . ":\n"
            . ($c->text ? mb_substr((string) $c->text, 0, 2000) : '(no words)') . ($c->hasMedia ? "\n(it also has a photo, sticker or GIF)" : '');
        if ($c->aiNote) {
            $out .= "\n\nTHE OWNER'S NOTE FOR THIS REPLY (follow it): " . $c->aiNote;
        }
        if ($c->draft && $c->aiNote) {
            $out .= "\n\nThe reply written before (write a new one): " . mb_substr((string) $c->draft, 0, 600);
        }

        return $out;
    }

    /**
     * The Comments manager's words (kept by FbComments::reportList when no comment could be picked out
     * of the page) read by the AI into comments. Returns how many new ones it kept.
     */
    public static function readPageFor(FbcSetting $row, Carbon $now): int
    {
        $v = (array) $row->values;
        $words = trim((string) ($v['pageWords'] ?? ''));
        $first = ! empty($v['pageWordsFirst']);
        // (2027-01-01) the read before the one these words are from: an older comment new here stays aside
        $since = ! empty($v['pageWordsSince']) && is_string($v['pageWordsSince']) ? Carbon::parse($v['pageWordsSince'], 'Asia/Manila') : null;
        unset($v['pageWords'], $v['pageWordsAt'], $v['pageWordsFirst'], $v['pageWordsSince']);
        $row->forceFill(['values' => $v])->save();
        if ($words === '' || ! StudioText::available()) {
            return 0;
        }
        $uid = (int) $row->usersId;
        $system = 'You read the words of Facebook\'s professional dashboard Comments manager page (copied as plain text, so the layout is gone) and pick out the comments people left on the owner\'s posts.'
            . "\nFor each comment give who wrote it (their name as shown), its words exactly as shown, when (as shown, like \"2h\" or \"3 days ago\"), the post it is on (the post's words or title as shown, if any) and whether the page shows the owner answered it already."
            . "\nLeave out the page's own words (menus, filters, buttons, counts, tips), the owner's own replies, and anything you are not sure is a comment. Never invent or change words."
            . "\nAnswer with a JSON array only: [{\"name\": \"\", \"text\": \"\", \"when\": \"\", \"post\": \"\", \"answered\": false}]. An empty array when there are none.";
        try {
            $list = StudioText::json(StudioText::complete($system, mb_substr($words, 0, 30000), 4000, 0.1, [], 90, 'low'));
        } catch (\Throwable $e) {
            Log::warning('Comments manager: the AI could not read the page', ['error' => $e->getMessage()]);
            FbComments::log($uid, 'error', 'The AI could not read the Comments manager\'s words: ' . StudioErrors::say($e, 'the AI could not be reached') . '.');

            return 0;
        }
        if (! is_array($list)) {
            return 0;
        }
        $rows = [];
        foreach (array_slice($list, 0, 80) as $x) {
            if (! is_array($x)) {
                continue;
            }
            // only words the page really shows
            $text = trim((string) ($x['text'] ?? ''));
            $name = trim((string) ($x['name'] ?? ''));
            if ($text === '' || $name === '' || mb_stripos($words, mb_substr($text, 0, 40)) === false || mb_stripos($words, $name) === false) {
                continue;
            }
            $rows[] = ['name' => $name, 'text' => $text, 'when' => (string) ($x['when'] ?? ''), 'postText' => (string) ($x['post'] ?? ''), 'answered' => ! empty($x['answered'])];
        }
        $taken = FbComments::takeComments($uid, $rows, $now, $first, $since);
        FbComments::log($uid, 'read', 'The AI read the Comments manager\'s words: ' . count($rows) . ' comment' . (count($rows) === 1 ? '' : 's') . ', ' . $taken['new'] . ' new.');

        return $taken['new'];
    }
}

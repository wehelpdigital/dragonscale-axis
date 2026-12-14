<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinComment;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinMerge;
use RuntimeException;

/**
 * The AI steps of a LinkedIn flow: messages, the AI decision (which path a reply goes down,
 * and why), AI replies, comments on their post, replies to their comment on my post and
 * connect notes. Every text is written in the admin's own voice (LinkedinAi::voiceText: their
 * name and the "how I write" of LinkedIn > Settings), with the step's instruction, the flow's
 * "about me" and what is known about the person. Uses the module's AI (LinkedinAi::complete:
 * Claude, GPT or Gemini; no temperature is sent to Claude). Throws RuntimeException with a
 * message fit for the screen.
 */
class LinkedinFlowAi
{
    public const MESSAGE_MAX = 1200;

    public const SKIP = 'SKIP';

    private LinkedinAi $ai;

    public function __construct(private LinkedinSetting $s)
    {
        $this->ai = new LinkedinAi($s);
    }

    public function available(): bool
    {
        return $this->ai->available();
    }

    /** A message to them (a first message, or a nudge after no reply), from the step's instruction. */
    public function message(LinkedinFlowRun $run, LinkedinFlow $flow, string $instruction): string
    {
        $talk = $this->conversation($run);
        $system = $this->ai->voiceText()
            . "\n\nYou write, as this person, a LinkedIn message to the person described below. Follow \"What to write\" exactly. Plain text, two to five short sentences, at most "
            . self::MESSAGE_MAX . ' characters. Personal and human, like a message from a real person, never a template: use their first name once, and one specific thing about them when it fits.'
            . ' No selling unless the instruction says so, no prices, no links unless given in the facts, no hashtags, no clichés ("I hope this message finds you well", "I came across your profile"), at most one emoji.'
            . ' Never invent facts, numbers, clients or experiences; use only what is given. Write in English unless the conversation is in another language.'
            . ($talk !== [] ? ' Do not repeat what was already said in the conversation.' : '')
            . ' Answer with the message only.';
        $user = $this->about($run) . $this->aboutMe($flow) . $this->talkText($talk)
            . "\n\nWhat to write:\n" . trim($instruction);

        return $this->fit($this->ai->cleanText($this->ai->complete($system, $user, 500, 0.8)), self::MESSAGE_MAX);
    }

    /**
     * Which path their reply goes down: one of $choices' keys (or "other"), and why in one sentence.
     *
     * @param  array<string, array{label: string, description: string}>  $choices
     * @return array{0: string, 1: string}
     */
    public function decide(LinkedinFlowRun $run, LinkedinFlow $flow, string $instruction, array $choices): array
    {
        $lines = [];
        foreach ($choices as $key => $c) {
            $lines[] = '- ' . $key . ': ' . $c['label'] . ($c['description'] !== '' ? ' (' . $c['description'] . ')' : '');
        }
        $lines[] = '- ' . LinkedinFlowGraph::OTHER_BRANCH . ': ' . LinkedinFlowGraph::OTHER_LABEL . ' (none of the above fits)';
        $system = 'You sort replies in a LinkedIn conversation for ' . ($this->s->myName() ?: 'a business owner') . '.'
            . ' Read the person\'s latest reply in the light of the whole conversation, follow "How to decide", and pick exactly one choice by its key.'
            . ' Answer with JSON only, nothing else: {"choice": "<key>", "reason": "<one short plain sentence on why>"}.';
        $user = (trim($instruction) !== '' ? "How to decide:\n" . trim($instruction) . "\n\n" : '')
            . "Choices:\n" . implode("\n", $lines)
            . "\n\n" . $this->about($run) . $this->talkText($this->conversation($run))
            . "\n\nTheir latest reply:\n" . mb_substr(trim((string) $run->replyText), 0, 3000);
        $raw = $this->ai->complete($system, $user, 300, 0.2);

        return self::parseDecision($raw, array_keys($choices), $choices);
    }

    /** @return array{0: string, 1: string} */
    public static function parseDecision(string $raw, array $keys, array $choices = []): array
    {
        $choice = null;
        $reason = '';
        if (preg_match('/\{.*\}/s', $raw, $m)) {
            $json = json_decode($m[0], true);
            if (is_array($json)) {
                $choice = is_scalar($json['choice'] ?? null) ? trim((string) $json['choice']) : null;
                $reason = is_scalar($json['reason'] ?? null) ? trim((string) $json['reason']) : '';
            }
        }
        if ($choice === null && preg_match('/"?choice"?\s*[:=]\s*"?([A-Za-z0-9_ -]+)/i', $raw, $m)) {
            $choice = trim($m[1]);
        }
        $picked = LinkedinFlowGraph::OTHER_BRANCH;
        if ($choice !== null) {
            $low = mb_strtolower($choice);
            foreach ($keys as $k) {
                if (mb_strtolower($k) === $low || mb_strtolower((string) ($choices[$k]['label'] ?? '')) === $low) {
                    $picked = $k;
                    break;
                }
            }
        }
        if ($reason === '') {
            $reason = $picked === LinkedinFlowGraph::OTHER_BRANCH ? 'None of the choices fitted their reply.' : 'It fitted this choice best.';
        }

        return [$picked, mb_substr($reason, 0, 400)];
    }

    /** An answer to their reply, or SKIP when it should not be answered (spam, hostile, sensitive). */
    public function reply(LinkedinFlowRun $run, LinkedinFlow $flow, string $instruction, string $facts): string
    {
        $system = $this->ai->voiceText()
            . "\n\nYou write, as this person, the next message in a LinkedIn conversation: an answer to what the other person just wrote. Read their reply carefully and answer what it actually says."
            . ' Follow "How to reply". Plain text, one to four short sentences, at most ' . self::MESSAGE_MAX . ' characters, warm and natural like a person typing.'
            . ' Use only the facts given: never invent prices, times, links, clients or promises. If they ask something the facts do not answer, say simply that you will check and get back to them.'
            . ' No hashtags, at most one emoji and only if they used one. Write in the language of their reply.'
            . ' If their reply is spam, hostile or abusive, or about something sensitive where an answer would not be welcome, answer exactly SKIP. Otherwise answer with the message only.';
        $user = $this->about($run) . $this->aboutMe($flow)
            . (trim($facts) !== '' ? "\n\nFacts you may use:\n" . trim($facts) : '')
            . $this->talkText($this->conversation($run))
            . "\n\nTheir reply to answer now:\n" . mb_substr(trim((string) $run->replyText), 0, 3000)
            . "\n\nHow to reply:\n" . trim($instruction);
        $text = $this->ai->cleanText($this->ai->complete($system, $user, 500, 0.7));
        if (preg_match('/^\W*SKIP\W*$/i', $text)) {
            return self::SKIP;
        }

        return $this->fit($text, self::MESSAGE_MAX);
    }

    /** A comment on their recent post (LinkedinAi::commentOnPost's rules), or LinkedinAi::SKIP / NOFIT. */
    public function comment(LinkedinFlowRun $run, string $instruction): string
    {
        $e = new LinkedinEngagement([
            'usersId' => $run->usersId,
            'prospectId' => $run->prospectId,
            'contactId' => $run->contactId,
            'authorName' => $run->name,
            'authorHeadline' => $run->headline,
            'postText' => $run->postText,
        ]);
        $e->id = 0;

        return $this->ai->commentOnPost($e, $instruction);
    }

    /** A reply to their comment on my post (LinkedinAi::replyToComment's rules). */
    public function commentReply(LinkedinComment $c, string $instruction): string
    {
        $post = LinkedinPost::find($c->postId);

        return $this->ai->replyToComment($c, (string) ($post->body ?? ''), $instruction);
    }

    /** A personal connect note (LinkedinAi::inviteNote's rules: at most 200 characters). */
    /** The personal connect note (the campaigns' prompt; a search flow's "who and why" notes come with it). */
    public function inviteNote(LinkedinFlowRun $run): string
    {
        $p = $this->person($run);

        return $this->ai->inviteNote($p, $this->search($p));
    }

    /** The thank-you to someone who just accepted (the campaigns' AI welcome message, word for word the same prompt). */
    public function welcome(LinkedinFlowRun $run): string
    {
        $p = $this->person($run);

        return $this->ai->welcomeMessage($p, $this->search($p));
    }

    /** The search record that found them (its notes: who the admin reaches out to, and why). */
    private function search(LinkedinProspect $p): ?\App\Models\LinkedinCampaign
    {
        return $p->campaignId ? \App\Models\LinkedinCampaign::find($p->campaignId) : null;
    }

    // ------------------------------------------------------------------

    /** The person as a prospect: theirs when a campaign found them, else one made from what the run knows (not saved). */
    public function person(LinkedinFlowRun $run): LinkedinProspect
    {
        $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
        if ($p) {
            return $p;
        }
        $p = new LinkedinProspect(['usersId' => $run->usersId, 'profileId' => $run->profileId, 'publicId' => $run->publicId,
            'fullName' => $run->name, 'headline' => $run->headline]);
        $p->id = 0;

        return $p;
    }

    /** Merge fields for a saved message or note. */
    public function fields(LinkedinFlowRun $run): array
    {
        return LinkedinMerge::forProspect($this->person($run), $this->s);
    }

    /** "About them" lines. */
    private function about(LinkedinFlowRun $run): string
    {
        $f = $this->fields($run);
        $lines = array_filter([
            'Name' => trim((string) ($f['full_name'] ?: $run->name)),
            'First name' => (string) $f['first_name'],
            'Headline' => (string) ($f['headline'] ?: $run->headline),
            'Role' => (string) $f['job_title'],
            'Business' => (string) $f['company'],
            'Location' => (string) $f['location'],
        ], fn ($v) => trim((string) $v) !== '');
        $out = "About them:\n" . ($lines ? collect($lines)->map(fn ($v, $k) => '- ' . $k . ': ' . mb_substr(trim((string) $v), 0, 300))->implode("\n") : '- (only their name is known)');
        if (trim((string) $run->postText) !== '') {
            $out .= "\n\nTheir recent LinkedIn post:\n" . mb_substr(trim((string) $run->postText), 0, 800);
        }

        return $out;
    }

    private function aboutMe(LinkedinFlow $flow): string
    {
        $about = trim((string) $flow->aboutMe) !== '' ? trim((string) $flow->aboutMe) : trim((string) $this->s->engageServices);

        return $about !== '' ? "\n\nAbout me and my work (context; bring it in only where it fits):\n" . mb_substr($about, 0, 1500) : '';
    }

    /**
     * The conversation so far, oldest first: what the flow sent and what they answered.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function conversation(LinkedinFlowRun $run, int $max = 12): array
    {
        $rows = LinkedinFlowEvent::where('runId', $run->id)->whereIn('type', ['sent', 'reply'])->orderByDesc('id')->limit($max)->get()->reverse();
        $out = [];
        foreach ($rows as $e) {
            $text = trim((string) (($e->detail ?? [])['text'] ?? ''));
            if ($text !== '') {
                $out[] = [$e->type === 'sent' ? 'Me' : 'Them', $text];
            }
        }

        return $out;
    }

    private function talkText(array $talk): string
    {
        if ($talk === []) {
            return '';
        }

        return "\n\nThe conversation so far (oldest first):\n" . collect($talk)->map(fn ($m) => '- ' . $m[0] . ': ' . str_replace("\n", ' ', mb_substr($m[1], 0, 600)))->implode("\n");
    }

    /** Too long despite the limit: whole sentences that fit. */
    private function fit(string $text, int $max): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, "\n") ?: 0);

        return $end > 100 ? trim(mb_substr($cut, 0, $end + 1)) : LinkedinMerge::fit($text, $max);
    }

    public static function fail(\Throwable $e): string
    {
        return $e instanceof RuntimeException ? $e->getMessage() : 'The AI could not answer: ' . mb_substr($e->getMessage(), 0, 200);
    }
}

<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The module's AI: writes comment replies and comments on prospects' posts with the provider set in
 * LinkedIn > Settings (Claude, GPT or Gemini). The wire formats are the ones
 * Lead Finder's LlmService already uses. Throws RuntimeException with a
 * message fit for the screen; callers decide what to do with it.
 */
class LinkedinAi
{
    private const TIMEOUT = 60;

    /** Output tokens for a model that thinks before it writes; the thinking is counted in them. */
    private const THINKING_ROOM = 4096;

    /** Claude models that take the server-side refusal fallback. */
    private const CLAUDE_FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    public function __construct(private LinkedinSetting $settings)
    {
    }

    public function available(): bool
    {
        return $this->settings->hasAi();
    }

    public function replyToComment(LinkedinComment $comment, string $postText, ?string $instructions = null): string
    {
        $system = $this->voice() . "\n\nYou reply, as this person, to comments on their own LinkedIn post. One or two short sentences, under 50 words, warm and specific to what the commenter said. Use the commenter's first name once if it reads naturally. No hashtags. Use an emoji only if the commenter used one. Never promise anything, quote prices or invent facts beyond the instructions. Answer with the reply text only.";
        $user = "My post:\n" . mb_substr(trim($postText), 0, 1500)
            . "\n\nComment by " . ($comment->authorName ?: 'a LinkedIn member')
            . ($comment->authorHeadline ? ' (' . $comment->authorHeadline . ')' : '') . ":\n" . trim((string) $comment->body);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I want to answer:\n" . trim((string) $instructions);
        }

        return LinkedinMerge::fit($this->clean($this->complete($system, $user, 300, 0.7)), 1250);
    }

    /**
     * (2026-12-31, the comments manager) A reply to a comment on the admin's own post, written after
     * reading the post, the other comments on it (the thread kept when it was read) and, for a reply in
     * a thread, the comment it answers; in the admin's way of answering (their own LinkedIn replies,
     * Studio > My writing). The AI may also advise skipping it (spam, a bot, nothing to answer).
     *
     * @return array{reply: string, skip: bool, why: ?string}
     */
    public function replyInThread(LinkedinComment $comment, string $postText, ?string $instructions = null, ?string $note = null): array
    {
        $uid = (int) $comment->usersId;
        $system = $this->voice()
            . "\n\nYou write the replies this person posts under the comments people leave on their own LinkedIn posts. You write AS them, in the first person: never say you are an AI or an assistant."
            . "\nRead the post first, then the other comments, then the comment to answer (and, for a reply in a thread, the comment it answers), so the reply fits the conversation."
            . "\n- Short like a real LinkedIn reply: one to three sentences, under 60 words; one line for a simple thanks."
            . "\n- Warm, professional and specific to what they said: a question gets a real, short answer; a compliment gets thanks and one thing to add; a different view gets a respectful answer."
            . "\n- Use their first name once if it reads naturally. Write in the comment's language (English unless they wrote in another)."
            . "\n- If they ask something the post does not answer (a price, a date, something private), never make it up: invite them to send a message."
            . "\n- No hashtags, no links, no sales pitch, no em dashes. An emoji only if they used one."
            . "\n- Never invent facts, results, clients, numbers or promises. Never copy the post's words back. Never repeat another reply word for word."
            . "\nSKIP: set \"skip\" to true (and still write a short reply in case they want one) when the comment is spam, a bot, an ad for something else, hateful, or needs no answer from them (people talking to each other, only tagging someone)."
            . \App\Services\Studio\StudioVoice::commentBlock($uid, 'linkedin')
            . "\nAnswer with JSON only, no other words: {\"reply\": \"the reply\", \"skip\": false, \"why\": \"a few words on what you answered, or why to skip\"}.";

        $user = 'THE POST:' . "\n" . (trim($postText) !== '' ? mb_substr(trim($postText), 0, 3000) : '(its words were not read: answer from the comment alone, and keep it general)');
        $around = [];
        $answers = null;
        foreach (array_slice((array) ($comment->thread ?? []), 0, LinkedinReplyEngine::THREAD_MAX) as $x) {
            if (! is_array($x) || trim((string) ($x['text'] ?? '')) === '') {
                continue;
            }
            $who = ! empty($x['mine']) ? 'YOU (the owner)' : (trim((string) ($x['name'] ?? '')) ?: 'Someone');
            if (! empty($x['answers'])) {
                $answers = $who . ': ' . mb_substr((string) $x['text'], 0, 600);
                continue;
            }
            $around[] = '- ' . $who . (! empty($x['reply']) ? ' (a reply)' : '') . ': ' . mb_substr((string) $x['text'], 0, 400);
        }
        if ($around) {
            $user .= "\n\nOTHER COMMENTS ON IT (for the feel of the talk; do not answer them):\n" . implode("\n", $around);
        }
        if ($answers !== null) {
            $user .= "\n\nTHE COMMENT IT ANSWERS (in the same thread):\n" . $answers;
        }
        $user .= "\n\nTHE COMMENT TO ANSWER, by " . ($comment->authorName ?: 'a LinkedIn member')
            . ($comment->authorHeadline ? ' (' . mb_substr((string) $comment->authorHeadline, 0, 200) . ')' : '') . ":\n" . mb_substr(trim((string) $comment->body), 0, 2000);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHOW I WANT TO ANSWER (follow it):\n" . trim((string) $instructions);
        }
        if (trim((string) $note) !== '') {
            $user .= "\n\nMY NOTE FOR THIS REPLY (follow it): " . trim((string) $note);
            if (trim((string) $comment->replyText) !== '') {
                $user .= "\n\nThe reply written before (write a new one): " . mb_substr((string) $comment->replyText, 0, 600);
            }
        }

        $raw = $this->complete($system, $user, 600, 0.7);
        $json = null;
        if (preg_match('/\{.*\}/su', $raw, $m)) {
            $json = json_decode($m[0], true);
        }
        if (is_array($json) && (isset($json['reply']) || ! empty($json['skip']))) {
            $reply = trim((string) ($json['reply'] ?? ''), " \t\n\r\0\x0B\"“”");
            $why = trim((string) ($json['why'] ?? ''));

            return ['reply' => $reply !== '' ? LinkedinMerge::fit($this->clean($reply), 1250) : '', 'skip' => ! empty($json['skip']),
                'why' => $why !== '' ? mb_substr($why, 0, 400) : null];
        }
        $reply = $this->clean($raw);
        if ($reply === '') {
            throw new RuntimeException('The AI did not write a reply. Try again.');
        }

        return ['reply' => LinkedinMerge::fit($reply, 1250), 'skip' => false, 'why' => null];
    }

    /** commentOnPost's answer when the post is not one to comment on (sensitive news, a job ad, nothing worth adding). */
    public const SKIP = 'SKIP';

    /** commentOnPost's answer when the admin's work must be in every comment and this post gives no honest way to bring it in. */
    public const NOFIT = 'NOFIT';

    /**
     * A comment on a target customer's post, or SKIP / NOFIT. With engageMention
     * on, the comment also shows, lightly, how the admin's work helps with what
     * the post is about: as a peer's experience, never a pitch.
     */
    public function commentOnPost(\App\Models\LinkedinEngagement $e, ?string $instructions = null): string
    {
        $mode = $this->settings->engageMentionMode();
        [$about, $who] = $this->poster($e);
        $system = $this->voice() . "\n\nYou write, as this person, a comment on someone else's LinkedIn post: " . $who . '. '
            . ($mode === 'off' ? 'One to three sentences, 15 to 60 words' : 'Two to four sentences, 20 to 70 words')
            . ", specific to what the post says: add a genuine thought, a short experience or a sincere question. Never generic praise (\"Great post!\", \"Thanks for sharing\"), never a sales pitch, no links, no hashtags, no @mentions, at most one emoji and only if it fits. Write in the post's language."
            . "\n\nMake it personal to the poster: use their first name once where it reads naturally, respond to a specific detail of their post, and where it fits, connect it to their role, business or place from \"About the poster\". It must not read like a comment that could sit under anyone else's post. Use only what is given about them; never guess facts about them or their business."
            . $this->mentionRules($mode)
            . "\n\nIf the post is about something sensitive (death, illness, layoffs, tragedy, politics, religion), is a job posting or an ad, or there is nothing meaningful to add, answer exactly SKIP. Otherwise answer with the comment text only.";
        $user = "About the poster:\n" . $about . "\n\nTheir post:\n" . mb_substr(trim((string) $e->postText), 0, 2500);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I like to comment:\n" . trim((string) $instructions);
        }
        // Many comments a week from one account: they must not all sound alike.
        $recent = \App\Models\LinkedinEngagement::active()->forUser($this->settings->usersId)->where('id', '!=', (int) $e->id)
            ->whereIn('status', ['commented', 'queued', 'held'])->whereNotNull('commentText')->where('commentText', '!=', '')
            ->orderByDesc('id')->limit(5)->pluck('commentText');
        if ($recent->isNotEmpty()) {
            $user .= "\n\nMy latest comments on other posts. Say it differently: do not reuse their openings, phrases or the way they bring in my work:\n"
                . $recent->map(fn ($c) => '- ' . str_replace("\n", ' ', mb_substr(trim((string) $c), 0, 300)))->implode("\n");
        }
        $text = $this->clean($this->complete($system, $user, 300, 0.8));
        if (preg_match('/^\W*SKIP\W*$/i', $text)) {
            return self::SKIP;
        }
        if (preg_match('/^\W*NOFIT\b/i', $text)) {
            return $mode === 'always' ? self::NOFIT : self::SKIP;
        }

        return LinkedinMerge::fit($text, 1250);
    }

    /**
     * What is known about the post's author, for a personal comment: their
     * first name, role, business and place, and how the admin knows them.
     *
     * @return array{0: string, 1: string} the "About the poster" lines, and who they are to the admin
     */
    private function poster(\App\Models\LinkedinEngagement $e): array
    {
        $prospect = $e->prospectId ? \App\Models\LinkedinProspect::find($e->prospectId) : null;
        $contact = ! $prospect && $e->contactId ? \App\Models\LinkedinContact::find($e->contactId) : null;
        if ($prospect) {
            $f = LinkedinMerge::forProspect($prospect, $this->settings);
        } else {
            $f = LinkedinMerge::forProspect(new \App\Models\LinkedinProspect([
                'firstName' => $contact?->firstName, 'lastName' => $contact?->lastName,
                'fullName' => $contact ? null : $e->authorName, 'headline' => $contact?->headline ?? $e->authorHeadline,
            ]), $this->settings);
        }
        $about = $this->aboutLines($f, $e->authorName, $e->authorHeadline);

        $connected = $contact || ($prospect && in_array($prospect->status, ['connected', 'messaged', 'followed_up', 'replied'], true));
        $who = $contact
            ? 'one of their own LinkedIn connections, someone they want to stay in touch with'
            : ($connected ? 'a potential customer who recently connected with them' : 'a potential customer they want to get to know (not connected yet)');

        return [$about !== '' ? $about : '- (nothing known beyond the post)', $who];
    }

    /** "- Name: …" lines about a person, from LinkedinMerge::forProspect fields. */
    private function aboutLines(array $f, ?string $name = null, ?string $headline = null): string
    {
        $lines = array_filter([
            'Name' => trim((string) ($f['full_name'] ?: $name)),
            'First name' => (string) $f['first_name'],
            'Headline' => (string) ($f['headline'] ?: $headline),
            'Role' => (string) $f['job_title'],
            'Business' => (string) $f['company'],
            'Location' => (string) $f['location'],
        ], fn ($v) => trim((string) $v) !== '');

        return collect($lines)->map(fn ($v, $k) => '- ' . $k . ': ' . mb_substr(trim((string) $v), 0, 300))->implode("\n");
    }

    /** The longest answer to a reply under the admin's comment. */
    public const ANSWER_MAX = 600;

    /**
     * The admin's answer to someone who replied under their comment on another
     * person's post (LinkedIn > Engage), or SKIP (spam, hostile, sensitive). The
     * AI reads the post, the admin's comment, the conversation so far and the
     * reply, and answers what the reply actually says. LinkedIn tags the person
     * at the start of a reply by itself, so the answer never opens with their name.
     */
    public function answerReply(\App\Models\LinkedinEngageReply $r, \App\Models\LinkedinEngagement $e, ?string $instructions = null): string
    {
        $system = $this->voice() . "\n\nThis person commented on someone's LinkedIn post, and someone replied to that comment. You write their answer to the reply, as them, in the same thread."
            . ' Read the reply carefully and answer what it actually says: a question gets a simple, honest answer; a point of theirs gets a response to that point; thanks or agreement gets a warm acknowledgement in your own words, maybe with one small follow-up thought.'
            . ' One to three short sentences, under 60 words, conversational, like a person talking. Write in the language of their reply.'
            . ' LinkedIn already puts their name at the start of the reply, so never start with their name or a greeting that uses it; use their first name later only if it reads naturally.'
            . ' No hashtags, no links, no @mentions, at most one emoji and only if they used one. Never a sales pitch: bring up your work only if they ask about it or how you could help, then say in one sentence how it helps and offer to continue in a message.'
            . ' Never invent facts, numbers or experiences beyond what is given, never promise anything, never quote prices, and do not repeat what the comment already said.'
            . "\n\nIf the reply is spam, an ad, hostile or abusive, or about something sensitive (death, illness, tragedy, politics, religion) where an answer would not be welcome, answer exactly SKIP. Otherwise answer with the reply text only.";
        $user = 'The post, by ' . ($e->authorName ?: 'a LinkedIn member') . ($e->authorHeadline ? ' (' . mb_substr($e->authorHeadline, 0, 200) . ')' : '') . ":\n"
            . mb_substr(trim((string) $e->postText), 0, 1500)
            . "\n\nMy comment on it:\n" . mb_substr(trim((string) $e->commentText), 0, 1250);
        $earlier = LinkedinEngageReplies::conversation($r);
        if ($earlier !== []) {
            $user .= "\n\nThe conversation under my comment so far (oldest first):\n"
                . collect($earlier)->map(fn ($m) => '- ' . $m[0] . ': ' . str_replace("\n", ' ', mb_substr(trim($m[1]), 0, 500)))->implode("\n");
        }
        $user .= "\n\nThe reply to answer now, by " . ($r->authorName ?: 'a LinkedIn member') . ($r->authorHeadline ? ' (' . mb_substr($r->authorHeadline, 0, 200) . ')' : '') . ":\n"
            . mb_substr(trim((string) $r->body), 0, 1500);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I like to comment:\n" . trim((string) $instructions);
        }
        $offer = trim((string) $this->settings->engageServices);
        if ($offer !== '') {
            $user .= "\n\nWhat I do (only if they ask about it):\n" . mb_substr($offer, 0, 600);
        }

        $text = $this->clean($this->complete($system, $user, 300, 0.7));
        if (preg_match('/^\W*SKIP\W*$/i', $text)) {
            return self::SKIP;
        }
        // Their name at the start anyway: taken off, since LinkedIn's tag already says it.
        $first = $r->firstName();
        if ($first !== '' && mb_strlen($first) > 1) {
            $full = preg_quote(trim((string) $r->authorName), '/');
            $text = (string) preg_replace('/^@?(?:(?:hi|hello|hey)\s+)?(?:' . $full . '|' . preg_quote($first, '/') . ')\s*[,!:\x{2014}\x{2013}-]\s*/iu', '', $text);
            $text = mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
        }
        if (mb_strlen($text) > self::ANSWER_MAX) {
            $cut = mb_substr($text, 0, self::ANSWER_MAX);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0);
            $text = $end > 80 ? mb_substr($cut, 0, $end + 1) : LinkedinMerge::fit($text, self::ANSWER_MAX);
        }

        return trim($text);
    }

    /** The longest connect note written: what LinkedIn takes from a free account (Premium takes 300). */
    public const NOTE_MAX = 200;

    /**
     * The note on a connect request to someone the admin has not met, personal
     * to them: their first name and one specific thing (their recent post when
     * Engage saw one, else their role, business or place), and why connecting
     * makes sense. Never a pitch. At most NOTE_MAX characters.
     */
    public function inviteNote(\App\Models\LinkedinProspect $p, ?\App\Models\LinkedinCampaign $campaign = null): string
    {
        $f = LinkedinMerge::forProspect($p, $this->settings);
        $system = $this->voice() . "\n\nYou write, as this person, the note on a LinkedIn connection request to someone they have not met yet: a potential customer."
            . ' At most ' . self::NOTE_MAX . ' characters (a hard limit: count them), one or two short sentences.'
            . " Make it personal: greet them by first name, mention one specific thing about them from what is given (their recent post if there is one, else their role, business or place), and say simply why connecting makes sense."
            . " Warm and human, like a note to a person, not a template. No selling, no pitch, no offer, no links, no hashtags, no clichés (\"I came across your profile\", \"impressive profile\", \"I'd love to add you to my network\"), at most one emoji. Use only what is given; never guess facts about them."
            . ' Answer with the note only.';
        $user = "About them:\n" . ($this->aboutLines($f) ?: '- (only their name is known)');
        $post = \App\Models\LinkedinEngagement::where('usersId', $this->settings->usersId)->where('prospectId', $p->id)
            ->whereNotNull('postText')->orderByDesc('postedAt')->value('postText');
        if (trim((string) $post) !== '') {
            $user .= "\n\nTheir recent LinkedIn post:\n" . mb_substr(trim((string) $post), 0, 800);
        }
        if ($campaign && trim((string) $campaign->notes) !== '') {
            $user .= "\n\nWho I am reaching out to, and why (my own notes):\n" . mb_substr(trim((string) $campaign->notes), 0, 600);
        }
        $offer = trim((string) $this->settings->engageServices);
        if ($offer !== '') {
            $user .= "\n\nWhat I do (for common ground only; do not pitch it):\n" . mb_substr($offer, 0, 600);
        }

        $note = $this->clean($this->complete($system, $user, 200, 0.8));
        // Too long despite the limit: keep whole sentences that fit.
        if (mb_strlen($note) > self::NOTE_MAX) {
            $cut = mb_substr($note, 0, self::NOTE_MAX);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0);
            $note = $end > 60 ? mb_substr($cut, 0, $end + 1) : LinkedinMerge::fit($note, self::NOTE_MAX);
        }

        return trim($note);
    }

    /** The longest welcome message written (LinkedIn takes far more; a first message stays short). */
    public const WELCOME_MAX = 600;

    /**
     * The first message to someone who has just accepted the connect request,
     * personal to them: thanks by first name, one specific thing about them
     * (their recent post when Engage saw one, else their role, business or
     * place) and one easy question that invites a reply. What the admin does may
     * be said in a few words as context, never as an offer. At most WELCOME_MAX
     * characters.
     */
    public function welcomeMessage(\App\Models\LinkedinProspect $p, ?\App\Models\LinkedinCampaign $campaign = null): string
    {
        $f = LinkedinMerge::forProspect($p, $this->settings);
        $system = $this->voice() . "\n\nYou write, as this person, the first LinkedIn message to someone who has just accepted their connection request: a potential customer they have not talked with yet."
            . ' At most ' . self::WELCOME_MAX . ' characters (a hard limit), two to four short sentences, plain text.'
            . ' Make it personal: thank them by first name for connecting, mention one specific thing about them from what is given (their recent post if there is one, else their role, business or place),'
            . ' and end with one easy, genuine question about them or their work that invites a reply.'
            . ' You may say in a few words what you do, as context, never as an offer.'
            . ' No selling, no pitch, no prices, no links, no meeting or call requests, no "let me know if you need anything", no hashtags,'
            . ' no clichés ("I hope this message finds you well", "I came across your profile", "Thanks for connecting!" on its own), at most one emoji.'
            . ' Do not repeat the connection note. Use only what is given; never guess facts about them. Answer with the message only.';
        $user = "About them:\n" . ($this->aboutLines($f) ?: '- (only their name is known)');
        $post = \App\Models\LinkedinEngagement::where('usersId', $this->settings->usersId)->where('prospectId', $p->id)
            ->whereNotNull('postText')->orderByDesc('postedAt')->value('postText');
        if (trim((string) $post) !== '') {
            $user .= "\n\nTheir recent LinkedIn post:\n" . mb_substr(trim((string) $post), 0, 800);
        }
        if (trim((string) $p->inviteNote) !== '') {
            $user .= "\n\nThe note I sent with the connection request (do not repeat it):\n" . mb_substr(trim((string) $p->inviteNote), 0, 300);
        }
        if ($campaign && trim((string) $campaign->notes) !== '') {
            $user .= "\n\nWho I am reaching out to, and why (my own notes):\n" . mb_substr(trim((string) $campaign->notes), 0, 600);
        }
        $offer = trim((string) $this->settings->engageServices);
        if ($offer !== '') {
            $user .= "\n\nWhat I do (context only; never an offer):\n" . mb_substr($offer, 0, 600);
        }

        $text = $this->clean($this->complete($system, $user, 400, 0.8));
        // Too long despite the limit: keep whole sentences that fit.
        if (mb_strlen($text) > self::WELCOME_MAX) {
            $cut = mb_substr($text, 0, self::WELCOME_MAX);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, "\n") ?: 0);
            $text = $end > 120 ? mb_substr($cut, 0, $end + 1) : LinkedinMerge::fit($text, self::WELCOME_MAX);
        }

        return trim($text);
    }

    /** How the comment brings in the admin's work (engageMention), for commentOnPost's instructions. */
    private function mentionRules(string $mode): string
    {
        if ($mode === 'off') {
            return '';
        }
        $offer = trim((string) $this->settings->engageServices);
        $what = "\n\nWhat this person offers and how it helps people:\n" . ($offer !== '' ? $offer : '(see "About them" above)');
        $how = 'the way a peer shares experience: something they have seen while helping people with this, or one practical idea from that work that fits the poster\'s situation. It must read as help, not an ad: no prices, no offers or discounts, no "DM me", "message me", "contact us", "check out", "we offer" or any other call to action, no links, and the business name at most once (leaving it out is fine). The comment still starts by responding to the post itself.';

        if ($mode === 'always') {
            return $what . "\n\nEvery comment also shows, lightly, how that work can help with what the post is about: in one short sentence or clause, " . $how
                . ' If there is no honest, natural way to connect that work to this post, answer exactly NOFIT instead of forcing it.';
        }

        return $what . "\n\nOnly when the post touches on something that work helps with, add one short sentence or clause showing how it helps, " . $how
            . ' When the post has nothing to do with that work, leave the work out completely; never force it.';
    }

    /**
     * The AI comments and replies that failed to be written (a bad key, a model that
     * refused the request) are tried again by linkedin:run: called once the AI
     * settings change or the AI test passes. Returns how many were put back.
     */
    public static function retryFailedDrafts(int $userId): int
    {
        $blank = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, '');
        $n = 0;
        foreach ([[\App\Models\LinkedinEngagement::class, 'commentText', 'The AI could not write a comment; write one here'],
            [LinkedinComment::class, 'replyText', 'The AI could not write a reply; write one here'],
            [\App\Models\LinkedinEngageReply::class, 'replyText', 'The AI could not write an answer; write one here']] as [$model, $column, $note]) {
            $rows = $model::active()->forUser($userId)->whereIn('status', ['held', 'queued'])->where($blank($column))->where('attempts', '>', 0);
            $n += (clone $rows)->where('statusNote', $note)->update(['attempts' => 0, 'lastError' => null, 'statusNote' => null]);
            $n += $rows->update(['attempts' => 0, 'lastError' => null]);
        }

        return $n;
    }

    /** A one-line answer that proves the key and model work. */
    public function test(): string
    {
        return $this->clean($this->complete('You answer in one short sentence.', 'Say hello to the DS AXIS LinkedIn module.', 60, 0.2));
    }

    /** The admin's voice (name and how they write), for other writers in the module (LinkedIn flows). */
    public function voiceText(): string
    {
        return $this->voice();
    }

    /** An answer tidied the way this class tidies its own (quotes, "Here is..." lines, bold marks). */
    public function cleanText(string $text): string
    {
        return $this->clean($text);
    }

    private function voice(): string
    {
        $name = $this->settings->myName();
        $voice = trim((string) $this->settings->aiVoice);

        return 'You are writing for ' . ($name !== '' ? $name : 'a business owner') . ' on LinkedIn.'
            . ($voice !== '' ? "\nAbout them and how they write:\n" . $voice : '');
    }

    /** Quotes or a "Here is your post:" line the model wrapped the answer in, taken off. */
    private function clean(string $text): string
    {
        $text = trim($text);
        $text = (string) preg_replace('/^(?:here(?:\'s| is)[^\n]*:\s*\n+)/i', '', $text);
        if (preg_match('/^"(.*)"$/su', $text, $m)) {
            $text = $m[1];
        }

        return trim(str_replace(['**', '__'], '', $text));
    }

    public function complete(string $system, string $user, int $maxTokens, float $temperature): string
    {
        if (! $this->available()) {
            throw new RuntimeException('Set up the AI provider and key in LinkedIn > Settings first.');
        }
        $key = (string) $this->settings->aiApiKey;
        $model = $this->settings->aiModelName();

        try {
            $text = match ((string) $this->settings->aiProvider) {
                'claude' => $this->askClaude($key, $model, $system, $user, $maxTokens, $temperature),
                'openai' => $this->askOpenAi($key, $model, $system, $user, $maxTokens, $temperature),
                default => $this->askGemini($key, $model, $system, $user, $maxTokens, $temperature),
            };
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RuntimeException('The AI could not be reached: ' . mb_substr($e->getMessage(), 0, 200));
        }
        if (trim($text) === '') {
            throw new RuntimeException('The AI answered with nothing. Try again.');
        }

        return $text;
    }

    /**
     * Claude. No temperature: current Claude models answer 400 to it ("`temperature`
     * is deprecated for this model"). Current models think before they write and the
     * thinking counts against max_tokens, so short jobs still get THINKING_ROOM, at
     * low effort to keep it small. The answer is every text block joined: a thinking
     * or fallback block can come first. Same wire format as Lead Finder's LlmService.
     */
    private function askClaude(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $headers = ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'];
        $body = [
            'model' => $model,
            'max_tokens' => max($max, self::THINKING_ROOM),
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];
        if (preg_match('/^claude-(fable|mythos)-|^claude-(opus|sonnet|haiku)-([5-9]|[1-9]\d)(\D|$)|^claude-opus-4-[5-9]|^claude-sonnet-4-6/', $model)) {
            $body['output_config'] = ['effort' => 'low'];
        }
        // If a safety check declines, Anthropic re-runs the request on a fallback model in the same call.
        if (in_array($model, self::CLAUDE_FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }
        $res = Http::withHeaders($headers)->timeout(self::TIMEOUT)->post('https://api.anthropic.com/v1/messages', $body);
        $this->check($res, 'Claude', 'error.message');

        $json = (array) $res->json();
        $text = collect((array) ($json['content'] ?? []))->where('type', 'text')->pluck('text')->implode('');
        $stop = (string) ($json['stop_reason'] ?? '');
        if ($stop === 'refusal') {
            throw new RuntimeException('Claude declined to write this' . (data_get($json, 'stop_details.explanation') ? ': ' . data_get($json, 'stop_details.explanation') : '.'));
        }
        if (trim($text) === '' && $stop === 'max_tokens') {
            throw new RuntimeException('Claude used its whole ' . $body['max_tokens'] . '-token limit thinking and wrote nothing. Try again, or pick a lighter model in Settings.');
        }

        return $text;
    }

    /**
     * OpenAI. Reasoning models (o1, o3, o4, gpt-5) take max_completion_tokens, which
     * also covers their reasoning, and refuse any temperature but the default.
     */
    private function askOpenAi(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $reasoning = (bool) preg_match('/^(o\d|gpt-5)/i', $model);
        $body = [
            'model' => $model,
            'max_completion_tokens' => $reasoning ? max($max, self::THINKING_ROOM) : $max,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];
        if (! $reasoning) {
            $body['temperature'] = $temp;
        }
        $res = Http::withToken($key)->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', $body);
        $this->check($res, 'OpenAI', 'error.message');

        $refusal = trim((string) data_get($res->json(), 'choices.0.message.refusal', ''));
        if ($refusal !== '') {
            throw new RuntimeException('OpenAI declined to write this: ' . mb_substr($refusal, 0, 200));
        }
        $text = (string) data_get($res->json(), 'choices.0.message.content', '');
        if (trim($text) === '' && data_get($res->json(), 'choices.0.finish_reason') === 'length') {
            throw new RuntimeException('OpenAI used its whole token limit reasoning and wrote nothing. Try again, or pick a lighter model in Settings.');
        }

        return $text;
    }

    /**
     * Gemini. 2.5 and later models think first, and the thinking counts against
     * maxOutputTokens: with a short limit they used it all and sent back no text,
     * so they get THINKING_ROOM. Gemini 3 wants its default temperature. The key goes
     * in a header, not the URL, so it stays out of logs.
     */
    private function askGemini(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $thinks = (bool) preg_match('/^gemini-(2\.5|[3-9])/i', $model);
        $config = ['maxOutputTokens' => $thinks ? max($max, self::THINKING_ROOM) : $max];
        if (! preg_match('/^gemini-[3-9]/i', $model)) {
            $config['temperature'] = $temp;
        }
        $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::TIMEOUT)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                'generationConfig' => $config,
            ]);
        $this->check($res, 'Gemini', 'error.message');

        $json = (array) $res->json();
        if ($blocked = data_get($json, 'promptFeedback.blockReason')) {
            throw new RuntimeException('Gemini refused the request (' . $blocked . ').');
        }
        $text = collect((array) data_get($json, 'candidates.0.content.parts', []))
            ->reject(fn ($part) => ! empty($part['thought']))->pluck('text')->filter()->implode('');
        $finish = (string) data_get($json, 'candidates.0.finishReason', '');
        if (trim($text) === '' && $finish === 'MAX_TOKENS') {
            throw new RuntimeException('Gemini used its whole token limit thinking and wrote nothing. Try again, or pick a lighter model in Settings.');
        }
        if (trim($text) === '' && $finish !== '' && $finish !== 'STOP') {
            throw new RuntimeException('Gemini stopped without an answer (' . $finish . ').');
        }

        return $text;
    }

    private function check($res, string $name, string $path): void
    {
        if ($res->successful()) {
            return;
        }
        $detail = (string) (data_get($res->json(), $path) ?: mb_substr((string) $res->body(), 0, 200));
        throw new RuntimeException($name . ' answered ' . $res->status() . ($detail !== '' ? ': ' . $detail : '.'));
    }
}

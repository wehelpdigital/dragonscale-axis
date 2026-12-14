<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\LlmService;

/**
 * The three AI jobs of a flow, through the module's LlmService (so the provider, the
 * model, the monthly AI spending limit and the cost meter all apply):
 *
 *  - decide():     read their reply, pick one of the owner's named branches (+ why), and
 *                  say whether they asked to stop (that always wins, whatever the flow says)
 *  - writeReply(): answer their reply, following the step's instruction and the facts
 *  - writeEmail(): write a Send email step's email from its instruction
 *
 * Every method returns ['ok' => bool, ..., 'capped' => bool, 'error' => ?string] and never
 * throws: 'capped' means the month's AI limit is reached (wait, do not fail).
 */
class FlowAi
{
    protected OutreachSetting $settings;

    protected LlmService $llm;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
        $this->llm = app()->makeWith(LlmService::class, ['settings' => $settings]);
    }

    public function configured(): bool
    {
        return $this->llm->isConfigured();
    }

    /**
     * @param  array<string, string>  $branches  key => "Label: description" (the fallback "other" included)
     * @return array{ok: bool, branch: ?string, reason: string, optOut: bool, capped: bool, error: ?string}
     */
    public function decide(string $instruction, array $branches, OutreachLead $lead, ?OutreachInboundMessage $reply, array $thread, string $about): array
    {
        $fail = ['ok' => false, 'branch' => null, 'reason' => '', 'optOut' => false, 'capped' => false, 'error' => null];

        $list = [];
        foreach ($branches as $key => $text) {
            $list[] = '- "' . $key . '": ' . $text;
        }

        $system = 'You sort email replies for a small business that emails other businesses (cold outreach). '
            . 'Read the prospect\'s newest reply, with the earlier emails for context, and pick exactly ONE choice from the list. '
            . 'Follow the owner\'s instruction. If no choice fits, pick "' . FlowGraph::OTHER_BRANCH . '". '
            . 'Also say if they ask to stop getting emails, to unsubscribe, to be removed, or call the email spam (optOut). '
            . 'The reply may be in English, Filipino or Taglish. '
            . 'Answer with JSON only: {"branch": "<choice key>", "reason": "<one short sentence in plain English>", "optOut": true or false}';

        $user = 'OWNER\'S INSTRUCTION:' . "\n" . ($instruction !== '' ? $instruction : 'Pick the choice that fits their reply best.') . "\n\n"
            . 'CHOICES (key: meaning):' . "\n" . implode("\n", $list) . "\n\n"
            . 'ABOUT THE PROSPECT:' . "\n" . $this->leadFacts($lead) . "\n\n"
            . ($about !== '' ? 'ABOUT THE OFFER:' . "\n" . FlowText::clip($about, 2000) . "\n\n" : '')
            . 'THEIR NEWEST REPLY:' . "\n" . $this->replyText($reply) . "\n\n"
            . 'THE CONVERSATION SO FAR (oldest first):' . "\n" . FlowThread::forPrompt($thread, 7000);

        $answer = $this->llm->completeJson($system, $user, 600);

        if (empty($answer)) {
            return array_merge($fail, ['capped' => $this->llm->spendCapped(), 'error' => $this->llm->lastError() ?: 'The AI gave no usable answer.']);
        }

        $branch = strtolower(trim((string) ($answer['branch'] ?? '')));

        if (!array_key_exists($branch, $branches)) {
            // a label instead of a key, or something made up: match labels, else the fallback
            $match = null;
            foreach ($branches as $key => $text) {
                if (stripos($text, (string) ($answer['branch'] ?? '')) === 0 && trim((string) ($answer['branch'] ?? '')) !== '') {
                    $match = $key;
                    break;
                }
            }
            $branch = $match ?? FlowGraph::OTHER_BRANCH;
        }

        return [
            'ok' => true,
            'branch' => $branch,
            'reason' => FlowText::clip((string) ($answer['reason'] ?? ''), 400),
            'optOut' => filter_var($answer['optOut'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'capped' => false,
            'error' => null,
        ];
    }

    /**
     * @return array{ok: bool, text: string, capped: bool, error: ?string}
     */
    public function writeReply(array $data, OutreachLead $lead, ?OutreachInboundMessage $reply, array $thread, string $about, string $note = ''): array
    {
        $system = $this->writerRules()
            . 'You are writing a reply to the prospect\'s newest email. Answer what they asked. '
            . 'Write in the language of their reply (English, Filipino or easy Taglish). '
            . 'Answer with JSON only: {"body": "the email text, plain text with line breaks, no subject line"}';

        $user = 'HOW TO REPLY (the owner\'s instruction):' . "\n" . trim((string) ($data['instruction'] ?? '')) . "\n\n"
            . (trim((string) ($data['facts'] ?? '')) !== '' ? 'FACTS FOR THIS REPLY:' . "\n" . trim((string) $data['facts']) . "\n\n" : '')
            . ($about !== '' ? 'ABOUT THE OFFER (the only facts you may use about prices, services and terms):' . "\n" . FlowText::clip($about, 3000) . "\n\n" : '')
            . ($note !== '' ? 'THE OWNER ALSO SAYS:' . "\n" . FlowText::clip($note, 1000) . "\n\n" : '')
            . 'ABOUT THE PROSPECT:' . "\n" . $this->leadFacts($lead) . "\n\n"
            . 'THEIR NEWEST REPLY:' . "\n" . $this->replyText($reply) . "\n\n"
            . 'THE CONVERSATION SO FAR (oldest first):' . "\n" . FlowThread::forPrompt($thread, 7000) . "\n\n"
            . 'Sign off with: ' . $this->senderName();

        $answer = $this->llm->completeJson($system, $user, 1200);
        $text = trim((string) ($answer['body'] ?? ''));

        if ($text === '') {
            return ['ok' => false, 'text' => '', 'capped' => $this->llm->spendCapped(), 'error' => $this->llm->lastError() ?: 'The AI gave no usable answer.'];
        }

        return ['ok' => true, 'text' => $text, 'capped' => false, 'error' => null];
    }

    /**
     * @return array{ok: bool, subject: string, text: string, capped: bool, error: ?string}
     */
    public function writeEmail(array $data, OutreachLead $lead, array $thread, string $about, bool $followUp, string $note = ''): array
    {
        $system = $this->writerRules()
            . ($followUp
                ? 'You are writing a follow-up email in an existing conversation; it goes as a reply in the same thread. '
                : 'You are writing the first email to a business that has never heard from the sender (a cold email). Make the subject line short and plain, no clickbait. ')
            . 'Write in plain English unless the instruction says otherwise. '
            . 'Answer with JSON only: {"subject": "subject line", "body": "the email text, plain text with line breaks"}';

        $user = 'WHAT TO WRITE (the owner\'s instruction):' . "\n" . trim((string) ($data['instruction'] ?? '')) . "\n\n"
            . ($about !== '' ? 'ABOUT THE OFFER (the only facts you may use about prices, services and terms):' . "\n" . FlowText::clip($about, 3000) . "\n\n" : '')
            . ($note !== '' ? 'THE OWNER ALSO SAYS:' . "\n" . FlowText::clip($note, 1000) . "\n\n" : '')
            . 'ABOUT THE PROSPECT:' . "\n" . $this->leadFacts($lead) . "\n\n"
            . ($followUp && !empty($thread) ? 'THE CONVERSATION SO FAR (oldest first):' . "\n" . FlowThread::forPrompt($thread, 6000) . "\n\n" : '')
            . 'Sign off with: ' . $this->senderName();

        $answer = $this->llm->completeJson($system, $user, 1200);
        $text = trim((string) ($answer['body'] ?? ''));
        $subject = trim(preg_replace('/\s+/', ' ', (string) ($answer['subject'] ?? '')));

        if ($text === '' || (!$followUp && $subject === '')) {
            return ['ok' => false, 'subject' => '', 'text' => '', 'capped' => $this->llm->spendCapped(), 'error' => $this->llm->lastError() ?: 'The AI gave no usable answer.'];
        }

        return ['ok' => true, 'subject' => mb_substr($subject, 0, 200), 'text' => $text, 'capped' => false, 'error' => null];
    }

    // ==================== PROMPT PIECES ====================

    protected function writerRules(): string
    {
        return 'You write short business emails for ' . $this->senderName() . ', a real person. '
            . 'Sound like a person, not a company: short sentences, plain warm words, line breaks between thoughts. '
            . 'No hype, no emoji, no exclamation marks, no "I hope this email finds you well". '
            . 'Use only the facts you are given. Never invent prices, discounts, dates, links, guarantees or promises; '
            . 'if something is not in the facts, say you will check and get back to them, or offer a short call. '
            . 'Do not add a subject line inside the body and do not add an unsubscribe line (it is added for you). ';
    }

    protected function senderName(): string
    {
        $name = trim((string) $this->settings->smtpFromName);

        return $name !== '' ? $name : 'the sender';
    }

    protected function leadFacts(OutreachLead $lead): string
    {
        $facts = [
            'Business: ' . (trim((string) $lead->businessName) ?: 'unknown'),
            'Type: ' . (trim((string) ($lead->aiCategory ?: $lead->category)) ?: 'unknown'),
            'Place: ' . (trim((string) $lead->display_location) ?: 'unknown'),
        ];

        if (trim((string) $lead->website) !== '') {
            $facts[] = 'Website: ' . trim((string) $lead->website);
        }

        if (trim((string) $lead->aiSearchNote) !== '') {
            $facts[] = 'Notes from research: ' . FlowText::clip((string) $lead->aiSearchNote, 600);
        }

        return implode("\n", $facts);
    }

    protected function replyText(?OutreachInboundMessage $reply): string
    {
        if (!$reply) {
            return '(no reply yet)';
        }

        $text = trim((string) $reply->bodyText) !== '' ? (string) $reply->bodyText : FlowText::toPlain((string) $reply->bodyHtml);

        return 'Subject: ' . (string) $reply->subject . "\n" . FlowText::clip(FlowText::newPart($text), 4000);
    }
}

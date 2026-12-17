<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Support\Collection;

/**
 * Which mailbox sends for what: a flow emails for its company (outreach_flows.companyId);
 * the company sends from its own mailbox, or from the main one (Settings > SMTP / IMAP)
 * when it is set to, or when the flow has no company.
 */
class Mailboxes
{
    protected OutreachSetting $base;

    protected int $userId;

    /** @var array<int, ?OutreachCompany> */
    protected array $companies = [];

    /** @var array<string, Mailbox> */
    protected array $byKey = [];

    /** @var array<int, ?int> flow id => company id */
    protected array $flowCompany = [];

    public function __construct(OutreachSetting $settings)
    {
        $this->base = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->base->usersId;
    }

    public function base(): OutreachSetting
    {
        return $this->base;
    }

    public function main(): Mailbox
    {
        if (!isset($this->byKey['main'])) {
            $this->byKey['main'] = new Mailbox('main', $this->base, null, $this->base);
        }

        return $this->byKey['main'];
    }

    public function company(?int $id): ?OutreachCompany
    {
        $id = (int) $id;

        if ($id <= 0 || !OutreachCompany::tableExists()) {
            return null;
        }

        if (!array_key_exists($id, $this->companies)) {
            // deleted ones too: an old conversation or email still names its company
            $this->companies[$id] = OutreachCompany::query()->forUser($this->userId)->where('id', $id)->first();
        }

        return $this->companies[$id];
    }

    public function forCompanyId(?int $companyId): Mailbox
    {
        $company = $this->company($companyId);

        if (!$company || $company->usesMainMailbox()) {
            return $this->main();
        }

        return $this->own($company);
    }

    public function forFlow(?OutreachFlow $flow): Mailbox
    {
        if ($flow) {
            $this->flowCompany[(int) $flow->id] = $flow->companyId ? (int) $flow->companyId : null;
        }

        return $this->forCompanyId($flow ? ($flow->companyId ? (int) $flow->companyId : null) : null);
    }

    public function forFlowId(?int $flowId): Mailbox
    {
        $flowId = (int) $flowId;

        if ($flowId <= 0) {
            return $this->main();
        }

        if (!array_key_exists($flowId, $this->flowCompany)) {
            $companyId = OutreachFlow::query()->where('id', $flowId)->value('companyId');
            $this->flowCompany[$flowId] = $companyId ? (int) $companyId : null;
        }

        return $this->forCompanyId($this->flowCompany[$flowId]);
    }

    /** The company a flow emails for (null = none). */
    public function companyIdOfFlow(?int $flowId): ?int
    {
        $this->forFlowId($flowId);

        return $this->flowCompany[(int) $flowId] ?? null;
    }

    public function byKey(string $key): ?Mailbox
    {
        if ($key === 'main') {
            return $this->main();
        }

        if (preg_match('/^c(\d+)$/', $key, $m)) {
            $company = $this->company((int) $m[1]);

            return $company && !$company->usesMainMailbox() ? $this->own($company) : null;
        }

        return null;
    }

    /** The active companies, in their order. */
    public function companies(): Collection
    {
        if (!OutreachCompany::tableExists() || $this->userId <= 0) {
            return collect();
        }

        $list = OutreachCompany::query()->active()->forUser($this->userId)->ordered()->get();

        foreach ($list as $company) {
            $this->companies[(int) $company->id] = $company;
        }

        return $list;
    }

    /**
     * Can any mailbox send (the main one, or a company's own)? Automatic sending may come on
     * then (2026-12-17: it asked for the main mailbox's SMTP while every flow sent from a
     * company's own).
     */
    public function anyCanSend(): bool
    {
        foreach ($this->all() as $mailbox) {
            if ($mailbox->smtpReady()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the switched-on flows need: the mailboxes they send from that cannot send (no
     * SMTP) or cannot read replies (no IMAP), by label. With no flow on, every mailbox
     * counts and one that can is enough.
     *
     * @param  iterable<\App\Modules\OutreachEngine\Models\OutreachFlow>  $onFlows
     * @return array{smtp: bool, imap: bool, noSmtp: string[], noImap: string[]}
     */
    public function readiness(iterable $onFlows): array
    {
        $used = [];
        foreach ($onFlows as $flow) {
            $mailbox = $this->forFlow($flow);
            $used[$mailbox->key] = $mailbox;
        }

        if (empty($used)) {
            $all = $this->all();

            return [
                'smtp' => $this->anyCanSend(),
                'imap' => (bool) array_filter($all, function (Mailbox $m) { return $m->imapReady(); }),
                'noSmtp' => [], 'noImap' => [],
            ];
        }

        $noSmtp = $noImap = [];
        foreach ($used as $mailbox) {
            if (!$mailbox->smtpReady()) {
                $noSmtp[] = $mailbox->label();
            }
            if (!$mailbox->imapReady()) {
                $noImap[] = $mailbox->label();
            }
        }

        return ['smtp' => empty($noSmtp), 'imap' => empty($noImap), 'noSmtp' => $noSmtp, 'noImap' => $noImap];
    }

    /**
     * The main mailbox and every active company's own mailbox, keyed.
     *
     * @return array<string, Mailbox>
     */
    public function all(): array
    {
        $all = ['main' => $this->main()];

        foreach ($this->companies() as $company) {
            if (!$company->usesMainMailbox()) {
                $all[$company->mailboxKey()] = $this->own($company);
            }
        }

        return $all;
    }

    protected function own(OutreachCompany $company): Mailbox
    {
        $key = $company->mailboxKey();

        if (!isset($this->byKey[$key])) {
            $this->byKey[$key] = new Mailbox($key, MailboxSettings::over($this->base, $company), $company, $this->base);
        }

        return $this->byKey[$key];
    }
}

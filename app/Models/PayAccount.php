<?php

namespace App\Models;

/**
 * One account buyers send money to (pay_accounts, Settings > Payments): a GCash
 * account or a bank account, with its QR code, a note for the buyer, on/off and
 * its place in the list. Shared by every business that sells on the web: no
 * usersId. The first ready account of each kind is the main one
 * (App\Services\Payments\PaySettings).
 */
class PayAccount extends BaseModel
{
    protected $table = 'pay_accounts';

    public const GCASH = 'gcash';

    public const BANK = 'bank';

    public const METHODS = [self::GCASH => 'GCash', self::BANK => 'Bank transfer'];

    protected $fillable = [
        'method', 'label', 'bankName', 'accountName', 'accountNumber', 'nameOnReceipt', 'branch',
        'qrPath', 'note', 'isEnabled', 'sortOrder', 'updatedBy', 'delete_status',
    ];

    protected $casts = [
        'isEnabled' => 'boolean',
        'sortOrder' => 'integer',
        'updatedBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** Shared by every admin: the "user" scope is every account. */
    public function scopeForUser($query, $userId)
    {
        return $query;
    }

    public function scopeOfMethod($query, string $method)
    {
        return $query->where('method', $method);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sortOrder')->orderBy('id');
    }

    public function isGcash(): bool
    {
        return $this->method === self::GCASH;
    }

    public function digits(): string
    {
        return (string) preg_replace('/\D/', '', (string) $this->accountNumber);
    }

    /**
     * Complete enough to show a buyer: GCash an 11-digit 09 number and a name; a bank
     * its name, the account name and a number with a digit in it.
     */
    public function isComplete(): bool
    {
        if ($this->isGcash()) {
            return (bool) preg_match('/^09\d{9}$/', $this->digits()) && trim((string) $this->accountName) !== '';
        }

        return trim((string) $this->bankName) !== '' && trim((string) $this->accountName) !== '' && preg_match('/\d/', (string) $this->accountNumber) === 1;
    }

    public function isReady(): bool
    {
        return $this->delete_status === 'active' && $this->isEnabled && $this->isComplete();
    }

    /** The name a receipt should show for it: as printed (masked), else the account name. */
    public function receiptName(): string
    {
        $printed = trim((string) $this->nameOnReceipt);

        return $printed !== '' ? $printed : trim((string) $this->accountName);
    }

    /** "GCash · 0956 904 4144", "BDO · ···· 4321". */
    public function shortLabel(): string
    {
        if ($this->isGcash()) {
            return 'GCash · '.self::spaced($this->digits(), true);
        }

        $digits = $this->digits();

        return trim((string) $this->bankName).' · '.(strlen($digits) > 4 ? '···· '.substr($digits, -4) : (string) $this->accountNumber);
    }

    /** "09569044144" -> "0956 904 4144"; a bank number in groups of four. */
    public static function spaced(string $number, bool $mobile = false): string
    {
        $d = (string) preg_replace('/\D/', '', $number);
        if ($mobile || (strlen($d) === 11 && str_starts_with($d, '09'))) {
            return strlen($d) === 11 ? substr($d, 0, 4).' '.substr($d, 4, 3).' '.substr($d, 7) : $d;
        }

        return $d === '' ? $number : trim(chunk_split($d, 4, ' '));
    }
}

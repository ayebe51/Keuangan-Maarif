<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Exceptions\ImmutableJournalException;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Organization\Traits\BelongsToTenant;
use App\Domain\Program\Models\Program;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalLine extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'journal_lines';

    protected $fillable = [
        'organization_id',
        'journal_entry_id',
        'line_number',
        'account_id',
        'debit',
        'credit',
        'description',
        'bank_account_id',
        'counterparty_id',
        'fund_id',
        'program_id',
        'receivable_id',
    ];

    protected $casts = [
        'line_number' => 'integer',
    ];

    protected function debit(): Attribute
    {
        return Attribute::make(
            get: fn ($val) => Money::of($val ?? '0.00')->getAmount(),
        );
    }

    protected function credit(): Attribute
    {
        return Attribute::make(
            get: fn ($val) => Money::of($val ?? '0.00')->getAmount(),
        );
    }

    protected static function booted(): void
    {
        $guardPosted = function (JournalLine $line, string $action) {
            $entry = $line->journalEntry ?: JournalEntry::withoutGlobalScopes()->find($line->journal_entry_id);
            if ($entry && ($entry->isPosted() || $entry->isReversed())) {
                throw new ImmutableJournalException($entry->entry_number, "{$action} lines of");
            }
        };

        static::creating(function (JournalLine $line) use ($guardPosted) {
            $guardPosted($line, 'add');
        });

        static::updating(function (JournalLine $line) use ($guardPosted) {
            $guardPosted($line, 'modify');
        });

        static::deleting(function (JournalLine $line) use ($guardPosted) {
            $guardPosted($line, 'delete');
        });
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }
}

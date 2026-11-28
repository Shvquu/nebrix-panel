<?php

declare(strict_types=1);

namespace Nebrix\Finance\Bank;

/**
 * One booked entry of a bank statement (CAMT.053 or bank CSV).
 */
final class StatementEntry
{
    public const CREDIT = 'credit';
    public const DEBIT = 'debit';

    /**
     * Values banks and payers put into reference fields when there is no
     * reference (compared without spaces, dots, dashes, slashes, underscores).
     */
    private const PLACEHOLDERS = ['NOTPROVIDED', 'NONREF', 'NOREF', 'NONE', 'NOTAVAILABLE', 'NA', 'NULL', 'KEINE', 'KEINEANGABE', 'KEINEREFERENZ', 'OHNE', 'OHNEREFERENZ'];

    /**
     * @param int $amount minor units, always positive
     * @param 'credit'|'debit' $direction
     * @param string|null $reference the entry's reference, if it has one (shown to staff)
     * @param bool $uniqueReference whether $reference was assigned by the bank and is unique per entry
     *        (CAMT AcctSvcrRef) – only then it serves as the duplicate key
     */
    public function __construct(
        public readonly string $bookingDate,
        public readonly ?string $valueDate,
        public readonly string $direction,
        public readonly int $amount,
        public readonly string $currency,
        public readonly string $counterpartyName,
        public readonly string $counterpartyIban,
        public readonly string $remittance,
        public readonly ?string $reference,
        public readonly bool $reversal = false,
        public readonly bool $uniqueReference = false,
    ) {
    }

    /** A reference as read from a file, or null when it is empty or a placeholder such as NOTPROVIDED or NONREF. */
    public static function reference(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $compact = strtoupper((string) preg_replace('/[\s.\-\/_]+/', '', $value));
        if ($compact === '' || in_array($compact, self::PLACEHOLDERS, true) || preg_match('/^0+$/', $compact) === 1) {
            return null;
        }

        return $value;
    }

    /**
     * Key for duplicate detection across imports: the bank's unique
     * reference when there is one; otherwise the content of the entry
     * (account, booking and value date, direction, amount, currency,
     * counterparty IBAN and name, remittance text, a non-unique reference
     * such as a payer's end-to-end ID) plus how often the same content
     * occurred before in the same file – two identical transfers on one day
     * stay two entries, the same file imported twice does not. References
     * chosen by the payer or placeholders (NOTPROVIDED, NONREF) are never the
     * key on their own: different transfers would collide.
     */
    public function hash(string $account, int $occurrence): string
    {
        $reference = self::reference($this->reference);
        if ($this->uniqueReference && $reference !== null) {
            return hash('sha256', implode('|', ['ref', $account, $reference]));
        }

        return hash('sha256', implode('|', [
            'content', $account, $this->bookingDate, (string) $this->valueDate, $this->direction, (string) $this->amount, $this->currency,
            $this->counterpartyIban, mb_strtolower($this->remittance), $this->counterpartyName, (string) $reference, (string) $occurrence,
        ]));
    }

    /** The content key without the occurrence (to count repetitions within a file). */
    public function contentKey(string $account): string
    {
        return $this->hash($account, 0);
    }
}

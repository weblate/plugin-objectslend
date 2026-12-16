<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity;

use Analog\Analog;
use ArrayObject;
use Galette\Core\Db;
use Safe\DateTimeImmutable;

/**
 * Rents
 *
 * @author Mélissa Djebel <melissa.djebel@gmx.net>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendRent
{
    public const string TABLE = 'rents';
    public const string PK = 'rent_id';

    //reserved ahead, then picked up; or cancelled before
    public const int STATE_RESERVED = 1;
    public const int STATE_ONGOING = 2;
    public const int STATE_RETURNED = 3;
    public const int STATE_CANCELLED = 4;
    /** Asked by a member, waiting for staff to accept it as a reservation */
    public const int STATE_REQUESTED = 5;

    /** @var array<string, string> */
    private array $fields = [
        'rent_id' => 'integer',
        'object_id' => 'integer',
        'date_begin' => 'datetime',
        'date_forecast' => 'datetime',
        'date_end' => 'datetime',
        'adherent_id' => 'integer',
        'comments' => 'text',
        'state' => 'integer',
        'date_reminder' => 'date',
        'date_overdue_notice' => 'date'
    ];
    private ?int $rent_id = null;
    private ?int $object_id = null;
    private string $date_begin;
    private ?string $date_forecast = null;
    private ?string $date_end = null;
    private ?int $adherent_id = null;
    private string $comments = '';
    private int $state = self::STATE_ONGOING;
    private ?string $date_reminder = null;
    private ?string $date_overdue_notice = null;

    //from joined tables
    private string $nom_adh = '';
    private string $prenom_adh = '';
    private string $object_name = '';

    /**
     * Default constructor
     *
     * @param Db                                 $zdb  Database instance
     * @param int|ArrayObject<string,mixed>|null $args Either an int with rent id, null, or a resultset row
     */
    public function __construct(private readonly Db $zdb, int|ArrayObject|null $args = null)
    {
        $this->date_begin = date('Y-m-d H:i:s');

        if (is_int($args)) {
            $select = $this->zdb->select(LEND_PREFIX . self::TABLE)
                    ->where([self::PK => $args]);
            $result = $this->zdb->execute($select);
            if ($result->count() == 1) {
                $this->loadFromRS($result->current());
            }
        } elseif (is_object($args)) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string,mixed> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $this->rent_id = (int)$r['rent_id'];
        $this->object_id = (int)$r['object_id'];
        $this->date_begin = (string)$r['date_begin'];
        $this->date_forecast = $r['date_forecast'] !== null ? (string)$r['date_forecast'] : null;
        $this->date_end = $r['date_end'] !== null ? (string)$r['date_end'] : null;
        $this->adherent_id = $r['adherent_id'] !== null ? (int)$r['adherent_id'] : null;
        $this->comments = (string)$r['comments'];
        $this->state = (int)($r['state'] ?? self::STATE_ONGOING);
        $this->date_reminder = isset($r['date_reminder']) ? (string)$r['date_reminder'] : null;
        $this->date_overdue_notice = isset($r['date_overdue_notice']) ? (string)$r['date_overdue_notice'] : null;

        if (isset($r['nom_adh'])) {
            $this->nom_adh = (string)$r['nom_adh'];
        }
        if (isset($r['prenom_adh'])) {
            $this->prenom_adh = (string)$r['prenom_adh'];
        }
        if (isset($r['object_name'])) {
            $this->object_name = (string)$r['object_name'];
        }
    }

    /**
     * Read the stored values again, others may have changed them
     */
    public function reload(): void
    {
        $select = $this->zdb->select(LEND_PREFIX . self::TABLE)
            ->where([self::PK => $this->rent_id]);
        $result = $this->zdb->execute($select);
        if ($result->count() == 1) {
            $this->loadFromRS($result->current());
        }
    }

    /**
     * Store the days the borrower was sent emails, and nothing else
     *
     * Object may have been given back while emails were sent.
     */
    public function storeNotices(): void
    {
        $update = $this->zdb->update(LEND_PREFIX . self::TABLE)
            ->set([
                'date_reminder' => $this->date_reminder,
                'date_overdue_notice' => $this->date_overdue_notice
            ])
            ->where([self::PK => $this->rent_id]);
        $this->zdb->execute($update);
    }

    /**
     * Store current element
     */
    public function store(): void
    {
        $need_transaction = !$this->zdb->inTransaction();
        try {
            if ($need_transaction) {
                $this->zdb->beginTransaction();
            }
            //an ongoing borrowing has no end yet: once it has one, the object came back
            if ($this->state === self::STATE_ONGOING && $this->date_end !== null) {
                $this->state = self::STATE_RETURNED;
            }

            $values = [];

            foreach (array_keys($this->fields) as $k) {
                $values[$k] = $this->$k;
            }

            if ($this->rent_id === null) {
                unset($values[self::PK]);
                $insert = $this->zdb->insert(LEND_PREFIX . self::TABLE)
                        ->values($values);
                $result = $this->zdb->execute($insert);
                if ($result->count() > 0) {
                    if ($this->zdb->isPostgres()) {
                        // @phpstan-ignore arguments.count (laminas does not respect its own interfaces)
                        $this->rent_id = (int)$this->zdb->driver->getLastGeneratedValue(
                            PREFIX_DB . 'lend_rents_id_seq'
                        );
                    } else {
                        $this->rent_id = (int)$this->zdb->driver->getLastGeneratedValue();
                    }
                    Analog::log(
                        'Rent #' . $this->rent_id . ' added.',
                        Analog::DEBUG
                    );
                } else {
                    throw new \Exception(_T("Rent has not been added", "objectslend"));
                }
            } else {
                $update = $this->zdb->update(LEND_PREFIX . self::TABLE)
                        ->set($values)
                        ->where([self::PK => $this->rent_id]);
                $this->zdb->execute($update);
            }
            if ($need_transaction) {
                $this->zdb->commit();
            }
        } catch (\Exception $e) {
            if ($need_transaction) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }

    /**
     * Get day the borrower was reminded of the expected return
     *
     * @return ?string Raw date
     */
    public function getDateReminder(): ?string
    {
        return $this->date_reminder;
    }

    /**
     * Set day the borrower was reminded of the expected return
     *
     * @param ?string $date Raw date
     */
    public function setDateReminder(?string $date): self
    {
        $this->date_reminder = $date;
        return $this;
    }

    /**
     * Get day the borrower was last told the object is late
     *
     * @return ?string Raw date
     */
    public function getDateOverdueNotice(): ?string
    {
        return $this->date_overdue_notice;
    }

    /**
     * Set day the borrower was last told the object is late
     *
     * @param ?string $date Raw date
     */
    public function setDateOverdueNotice(?string $date): self
    {
        $this->date_overdue_notice = $date;
        return $this;
    }

    /**
     * Get ID
     */
    public function getId(): ?int
    {
        return $this->rent_id;
    }

    /**
     * Get object ID
     */
    public function getObjectId(): ?int
    {
        return $this->object_id;
    }

    /**
     * Set object ID
     *
     * @param int $object_id Object ID
     */
    public function setObjectId(int $object_id): self
    {
        $this->object_id = $object_id;
        return $this;
    }

    /**
     * Get member ID
     */
    public function getAdherentId(): ?int
    {
        return $this->adherent_id;
    }

    /**
     * Set member ID
     *
     * @param ?int $adherent_id Member ID, null or 0 (superadmin) for none
     */
    public function setAdherentId(?int $adherent_id): self
    {
        $this->adherent_id = $adherent_id > 0 ? $adherent_id : null;
        return $this;
    }

    /**
     * Get comments
     */
    public function getComments(): string
    {
        return $this->comments;
    }

    /**
     * Set comments
     *
     * @param string $comments Comments
     */
    public function setComments(string $comments): self
    {
        $this->comments = $comments;
        return $this;
    }

    /**
     * Get localized begin date and time
     */
    public function getDateBegin(): string
    {
        return $this->formatDate($this->date_begin, _T('Y-m-d H:i', 'objectslend'));
    }

    /**
     * Set begin date and time
     *
     * @param string $date Date and time, localized or not
     */
    public function setDateBegin(string $date): self
    {
        $this->date_begin = $this->parseDate($date, datetime: true) ?? $this->date_begin;
        return $this;
    }

    /**
     * Get localized expected return date
     */
    public function getDateForecast(): string
    {
        return $this->formatDate($this->date_forecast, _T('Y-m-d'));
    }

    /**
     * Set expected return date
     *
     * @param string $date Date, localized or not
     */
    public function setDateForecast(string $date): self
    {
        $this->date_forecast = $this->parseDate($date, datetime: false);
        return $this;
    }

    /**
     * Get number of rent days, from begin to expected return, both included
     *
     * One when there is no expected return date.
     */
    public function getDays(): int
    {
        if ($this->date_forecast === null) {
            return 1;
        }
        $begin = new DateTimeImmutable(substr($this->date_begin, 0, 10));
        $end = new DateTimeImmutable(substr($this->date_forecast, 0, 10));
        return max(1, (int)$begin->diff($end)->format('%r%a') + 1);
    }

    /**
     * Get localized end date and time
     */
    public function getDateEnd(): string
    {
        return $this->formatDate($this->date_end, _T('Y-m-d H:i', 'objectslend'));
    }

    /**
     * Set end date and time
     *
     * @param string $date Date and time, localized or not
     */
    public function setDateEnd(string $date): self
    {
        $this->date_end = $this->parseDate($date, datetime: true);
        return $this;
    }

    /**
     * Get state, one of the STATE_* constants
     */
    public function getState(): int
    {
        return $this->state;
    }

    /**
     * Set state
     *
     * @param int $state One of the STATE_* constants
     */
    public function setState(int $state): self
    {
        $this->state = $state;
        return $this;
    }

    /**
     * Is it a reservation, not picked up yet?
     */
    public function isReserved(): bool
    {
        return $this->state === self::STATE_RESERVED;
    }

    /**
     * Is it a request, waiting for staff to accept it?
     */
    public function isRequested(): bool
    {
        return $this->state === self::STATE_REQUESTED;
    }

    /**
     * Was it cancelled before being picked up?
     */
    public function isCancelled(): bool
    {
        return $this->state === self::STATE_CANCELLED;
    }

    /**
     * Can a reservation be picked up today?
     *
     * Its first day has come, and its last one has not passed.
     */
    public function isPickupDay(): bool
    {
        $today = date('Y-m-d');
        return $this->isReserved()
            && substr($this->date_begin, 0, 10) <= $today
            && ($this->date_forecast === null || substr($this->date_forecast, 0, 10) >= $today);
    }

    /**
     * Get raw begin date, without time
     */
    public function getRawDateBegin(): string
    {
        return substr($this->date_begin, 0, 10);
    }

    /**
     * Get raw expected return date, without time
     */
    public function getRawDateForecast(): ?string
    {
        return $this->date_forecast !== null ? substr($this->date_forecast, 0, 10) : null;
    }

    /**
     * Get localized begin date, without time
     */
    public function getDayBegin(): string
    {
        return $this->formatDate($this->date_begin, _T('Y-m-d'));
    }

    /**
     * Get member name, when loaded from a repository
     */
    public function getMemberName(): string
    {
        return trim($this->nom_adh . ' ' . $this->prenom_adh);
    }

    /**
     * Get borrowed object name, when loaded from a repository
     */
    public function getObjectName(): string
    {
        return $this->object_name;
    }

    /**
     * Format a date
     *
     * @param ?string $date   Raw date
     * @param string  $format Output format
     */
    private function formatDate(?string $date, string $format): string
    {
        if ($date === null || $date === '') {
            return '';
        }
        return (new \DateTime($date))->format($format);
    }

    /**
     * Parse a date, localized or not
     *
     * @param string $value    Date
     * @param bool   $datetime Whether value has a time
     *
     * @return ?string Raw date, null if it cannot be parsed
     */
    private function parseDate(string $value, bool $datetime): ?string
    {
        $fmt = 'Y-m-d';
        $tfmt = __('Y-m-d');
        if ($datetime) {
            $fmt .= ' H:i:s';
            $tfmt = __($fmt, 'objectslend');
        }

        $d = \DateTime::createFromFormat($tfmt, $value);
        if ($d === false) {
            //try with non localized date
            $d = \DateTime::createFromFormat($fmt, $value);
        }
        if ($d === false) {
            Analog::log(
                sprintf('Invalid date %1$s, required %2$s or %3$s', $value, $tfmt, $fmt),
                Analog::WARNING
            );
            return null;
        }
        return $d->format($fmt);
    }
}

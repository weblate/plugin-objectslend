<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\GaletteMail;
use Galette\Core\I18n;
use Galette\Core\Logs;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences as CorePreferences;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use Slim\Routing\RouteParser;
use Throwable;

/**
 * Emails sent to borrowers
 *
 * Texts are core ones, declared by the plugin: they are edited from the
 * emails content page. A mail that cannot be sent is logged, and never
 * stops a borrowing.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Notifier
{
    /** Object has been borrowed */
    public const string TEXT_TAKEN = 'lend_taken';
    /** Object has been reserved for later */
    public const string TEXT_RESERVED = 'lend_reserved';
    /** Request has been declined by staff */
    public const string TEXT_DECLINED = 'lend_declined';
    /** Object is expected back tomorrow */
    public const string TEXT_REMINDER = 'lend_reminder';
    /** Object was expected back before today */
    public const string TEXT_OVERDUE = 'lend_overdue';

    /** Days between two notices of a late return */
    public const int OVERDUE_INTERVAL = 7;

    /**
     * Constructor
     *
     * @param Db              $zdb         Database instance
     * @param CorePreferences $preferences Core preferences
     * @param LendPreferences $lendsprefs  Plugin preferences
     * @param ObjectFactory   $factory     Object factory
     * @param I18n            $i18n        I18n instance
     * @param RouteParser     $routeparser Route parser
     */
    public function __construct(
        private Db $zdb,
        private CorePreferences $preferences,
        private LendPreferences $lendsprefs,
        private ObjectFactory $factory,
        private I18n $i18n,
        private RouteParser $routeparser
    ) {
    }

    /**
     * Get default texts, translated in current language
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
     */
    public static function getTexts(): array
    {
        return [
            [
                'tref'      => self::TEXT_TAKEN,
                'tsubject'  => _T("[{ASSO_NAME}] You borrowed {OBJECT_NAME}", "objectslend"),
                'tbody'     => _T(
                    //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                    "Hello {NAME_ADH},\n\n"
                    . "You borrowed {OBJECT_NAME} on {RENT_BEGIN}; please give it back by {RENT_FORECAST}.\n\n"
                    . "{OBJECT_URL}\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)",
                    "objectslend"
                ),
                'tcomment'  => _T("Object borrowed", "objectslend")
            ],
            [
                'tref'      => self::TEXT_RESERVED,
                'tsubject'  => _T("[{ASSO_NAME}] You reserved {OBJECT_NAME}", "objectslend"),
                'tbody'     => _T(
                    //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                    "Hello {NAME_ADH},\n\n"
                    . "{OBJECT_NAME} is reserved for you from {RENT_BEGIN} to {RENT_FORECAST}. Come and pick it up from the first day.\n\n"
                    . "{OBJECT_URL}\n\n"
                    . "See you soon!\n\n"
                    . "(this email was sent automatically)",
                    "objectslend"
                ),
                'tcomment'  => _T("Object reserved", "objectslend")
            ],
            [
                'tref'      => self::TEXT_DECLINED,
                'tsubject'  => _T("[{ASSO_NAME}] Your request for {OBJECT_NAME} has been declined", "objectslend"),
                'tbody'     => _T(
                    //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                    "Hello {NAME_ADH},\n\n"
                    . "We are sorry: your request to borrow {OBJECT_NAME} from {RENT_BEGIN} to {RENT_FORECAST} has been declined.\n\n"
                    . "{DECLINE_REASON}\n\n"
                    . "{OBJECT_URL}\n\n"
                    . "(this email was sent automatically)",
                    "objectslend"
                ),
                'tcomment'  => _T("Borrowing request declined", "objectslend")
            ],
            [
                'tref'      => self::TEXT_REMINDER,
                'tsubject'  => _T("[{ASSO_NAME}] {OBJECT_NAME} is expected back tomorrow", "objectslend"),
                'tbody'     => _T(
                    //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                    "Hello {NAME_ADH},\n\n"
                    . "You borrowed {OBJECT_NAME} on {RENT_BEGIN}; please give it back tomorrow, {RENT_FORECAST}.\n\n"
                    . "{OBJECT_URL}\n\n"
                    . "Thank you!\n\n"
                    . "(this email was sent automatically)",
                    "objectslend"
                ),
                'tcomment'  => _T("Object return reminder", "objectslend")
            ],
            [
                'tref'      => self::TEXT_OVERDUE,
                'tsubject'  => _T("[{ASSO_NAME}] {OBJECT_NAME} should have been given back", "objectslend"),
                'tbody'     => _T(
                    //TRANS: do not translate words between braces, such as {ASSO_NAME}: they are replaced when the email is sent
                    "Hello {NAME_ADH},\n\n"
                    . "You borrowed {OBJECT_NAME} on {RENT_BEGIN}, and it was expected back on {RENT_FORECAST}. Please give it back as soon as possible: other members may be waiting for it.\n\n"
                    . "{OBJECT_URL}\n\n"
                    . "Thank you!\n\n"
                    . "(this email was sent automatically)",
                    "objectslend"
                ),
                'tcomment'  => _T("Object returned late", "objectslend")
            ]
        ];
    }

    /**
     * Get patterns texts may use, besides core ones
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    public static function getPatterns(): array
    {
        return [
            'object_name'       => [
                'title'     => _T("Object name", "objectslend"),
                'pattern'   => '/{OBJECT_NAME}/'
            ],
            'object_url'        => [
                'title'     => _T("Object page address", "objectslend"),
                'pattern'   => '/{OBJECT_URL}/'
            ],
            'rent_begin'        => [
                'title'     => _T("First day of the borrowing", "objectslend"),
                'pattern'   => '/{RENT_BEGIN}/'
            ],
            'rent_forecast'     => [
                'title'     => _T("Expected return day", "objectslend"),
                'pattern'   => '/{RENT_FORECAST}/'
            ],
            'decline_reason'    => [
                'title'     => _T("Why a request has been declined", "objectslend"),
                'pattern'   => '/{DECLINE_REASON}/'
            ]
        ];
    }

    /**
     * Are emails sent to borrowers?
     */
    public function isEnabled(): bool
    {
        return $this->lendsprefs->isEnabled(LendPreferences::NOTIFY_BORROWERS)
            && $this->preferences->pref_mail_method > GaletteMail::METHOD_DISABLED;
    }

    /**
     * Send an email about a rent to its borrower
     *
     * @param string      $ref    Text reference, one of the TEXT_* constants
     * @param LendRent    $rent   Rent
     * @param ?LendObject $object Rent object, loaded from the rent if not given
     * @param string      $reason Why a request has been declined
     *
     * @return bool Whether the email has been sent
     */
    public function notify(string $ref, LendRent $rent, ?LendObject $object = null, string $reason = ''): bool
    {
        if (!$this->isEnabled() || $rent->getAdherentId() === null) {
            return false;
        }

        $current_lang = $this->i18n->getID();
        try {
            $member = $this->factory->make(Adherent::class, ['args' => $rent->getAdherentId()]);
            if ($member->id === null || $member->getEmail() === '') {
                Analog::log(
                    'Lend email "' . $ref . '" not sent: member #' . $rent->getAdherentId() . ' has no email address.',
                    Analog::INFO
                );
                return false;
            }
            $object ??= new LendObject($this->zdb, (int)$rent->getObjectId());

            //dates are written in the language of the member
            $this->i18n->changeLanguage($member->language);

            $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
            $texts->setMember($member)->setNoContribution();
            $texts->getTexts($ref, $member->language);
            $texts->setReplacements([
                'object_name'   => $object->getName(),
                'object_url'    => $this->preferences->getURL()
                    . $this->routeparser->urlFor('objectslend_object', ['id' => (string)$object->getId()]),
                'rent_begin'    => $rent->getDayBegin(),
                'rent_forecast' => $rent->getDateForecast(),
                'decline_reason' => $reason
            ]);

            $mail = $this->factory->make(GaletteMail::class);
            $mail->setSubject($texts->getSubject());
            $mail->setRecipients([$member->getEmail() => $member->sname]);
            $mail->setMessage($texts->getBody());
            $sent = $mail->send() === GaletteMail::MAIL_SENT;
            if (!$sent) {
                Analog::log(
                    'Lend email "' . $ref . '" for rent #' . $rent->getId() . ' has not been sent: '
                    . implode(', ', $mail->getErrors()),
                    Analog::WARNING
                );
            }
            return $sent;
        } catch (Throwable $e) {
            Logs::exception($e, 'Lend email "' . $ref . '" for rent #' . $rent->getId() . ' has not been sent.', Analog::WARNING);
            return false;
        } finally {
            $this->i18n->changeLanguage($current_lang);
        }
    }

    /**
     * Remind borrowers of objects expected back tomorrow
     *
     * Each borrowing is reminded once.
     *
     * @return int Number of emails sent
     */
    public function sendReminders(): int
    {
        $sent = 0;
        foreach ((new Repository\Rents($this->zdb))->getToRemind() as $rent) {
            if ($this->notify(self::TEXT_REMINDER, $rent)) {
                $rent->setDateReminder(date('Y-m-d'))->storeNotices();
                ++$sent;
            }
        }
        return $sent;
    }

    /**
     * Tell borrowers about objects not given back in time
     *
     * A late borrowing is told about the day after its expected return, then
     * every OVERDUE_INTERVAL days.
     *
     * @return int Number of emails sent
     */
    public function sendOverdueNotices(): int
    {
        $sent = 0;
        foreach ((new Repository\Rents($this->zdb))->getOverdueToNotify(self::OVERDUE_INTERVAL) as $rent) {
            if ($this->notifyOverdue($rent)) {
                ++$sent;
            }
        }
        return $sent;
    }

    /**
     * Tell a borrower an object is late, and record it
     *
     * @param LendRent $rent Ongoing rent
     */
    public function notifyOverdue(LendRent $rent): bool
    {
        if ($this->notify(self::TEXT_OVERDUE, $rent)) {
            $rent->setDateOverdueNotice(date('Y-m-d'))->storeNotices();
            return true;
        }
        return false;
    }
}

<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use Galette\Core\GaletteMail;
use Galette\Core\ScheduledTasks\SendingHour;
use Galette\Tests\Fixtures\RecordingPHPMailer;
use Galette\Tests\GaletteTestCase;
use GaletteObjectsLend\Console\Reminders;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\LendPreferences;
use GaletteObjectsLend\ScheduledTasks\RemindersTask;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\strtotime;

/**
 * Emails to borrowers tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Notifier extends GaletteTestCase
{
    protected int $seed = 20261216093012;
    protected bool $load_plugins = true;

    private int $object_id;
    /** @var array<string,mixed> */
    private array $orig_prefs;
    private RecordingPHPMailer $mailer;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->orig_prefs = [];
        foreach (array_keys(LendPreferences::getSchema()) as $name) {
            $this->orig_prefs[$name] = $this->preferences->getPluginValue($name);
        }
        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 1, $this->login));

        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_email = 'sender@example.com';
        $this->mailer = new RecordingPHPMailer();
        GaletteMail::setMailerFactory(fn(): RecordingPHPMailer => $this->mailer);

        $object = new LendObject($this->zdb);
        $object->setName('Drill & bits');
        $object->store();
        $this->object_id = (int)$object->getId();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        foreach ($this->orig_prefs as $name => $value) {
            $this->preferences->setValue($name, $value, $this->login);
        }

        $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
            ->set([LendRent::PK => null]);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . LendObject::TABLE);
        $this->zdb->execute($delete);
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Get notifier
     */
    private function getNotifier(): \GaletteObjectsLend\Notifier
    {
        return $this->container->make(\GaletteObjectsLend\Notifier::class);
    }

    /**
     * Store a rent of member one
     *
     * @param int     $begin    Days from today the rent began
     * @param int     $forecast Days from today the object is expected back
     * @param ?string $notice   Day the borrower was last told the object is late
     */
    private function addRent(int $begin, int $forecast, ?string $notice = null): LendRent
    {
        $rent = new LendRent($this->zdb);
        $rent
            ->setObjectId($this->object_id)
            ->setAdherentId((int)$this->getMemberOne()->id)
            ->setDateBegin(date('Y-m-d H:i:s', (int)strtotime($begin . ' days')))
            ->setDateForecast(date('Y-m-d', (int)strtotime($forecast . ' days')))
            ->setDateOverdueNotice($notice);
        $rent->store();
        return $rent;
    }

    /**
     * Texts are listed with core ones, with their patterns
     */
    public function testTexts(): void
    {
        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $refs = array_column($texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG), 'tref');
        foreach (\GaletteObjectsLend\Notifier::getTexts() as $text) {
            $this->assertContains($text['tref'], $refs);
            $this->assertLessThanOrEqual(20, strlen($text['tref']));
        }

        $texts->setCurrent(\GaletteObjectsLend\Notifier::TEXT_OVERDUE);
        $legend = $texts->getLegend();
        $this->assertSame('Galette Objects Lend', $legend['plugin']['title']);
        $this->assertArrayHasKey('object_url', $legend['plugin']['patterns']);
        $this->assertArrayHasKey('decline_reason', $legend['plugin']['patterns']);
    }

    /**
     * Borrower is sent an email, with the object and its page
     */
    public function testNotify(): void
    {
        $rent = $this->addRent(begin: 0, forecast: 3);
        $this->assertTrue($this->getNotifier()->notify(\GaletteObjectsLend\Notifier::TEXT_TAKEN, $rent));

        $this->assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        $this->assertSame([$this->getMemberOne()->getEmail()], $mail['recipients']);
        $this->assertStringContainsString('You borrowed Drill & bits', $mail['subject']);
        $this->assertStringContainsString(
            'please give it back by ' . date('Y-m-d', (int)strtotime('3 days')),
            $mail['body']
        );
        $this->assertStringContainsString(
            $this->routeparser->urlFor('objectslend_object', ['id' => (string)$this->object_id]),
            $mail['body']
        );
    }

    /**
     * Nothing is sent when emails to borrowers or emailing are disabled
     */
    public function testDisabled(): void
    {
        $rent = $this->addRent(begin: 0, forecast: 3);

        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 0, $this->login));
        $this->assertFalse($this->getNotifier()->isEnabled());
        $this->assertFalse($this->getNotifier()->notify(\GaletteObjectsLend\Notifier::TEXT_TAKEN, $rent));

        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 1, $this->login));
        $this->preferences->pref_mail_method = GaletteMail::METHOD_DISABLED;
        $this->assertFalse($this->getNotifier()->isEnabled());
        $this->assertFalse($this->getNotifier()->notify(\GaletteObjectsLend\Notifier::TEXT_TAKEN, $rent));

        $this->assertCount(0, $this->mailer->sent);
    }

    /**
     * Borrowers are reminded the day before, and told about late objects once a week
     */
    public function testReminders(): void
    {
        $due = $this->addRent(begin: -3, forecast: 1);
        //borrowed today: its borrower knows
        $this->addRent(begin: 0, forecast: 1);
        $this->addRent(begin: -3, forecast: 2);
        $late = $this->addRent(begin: -10, forecast: -2);
        $this->addRent(begin: -10, forecast: -2, notice: date('Y-m-d', (int)strtotime('-3 days')));
        $late_again = $this->addRent(begin: -20, forecast: -12, notice: date('Y-m-d', (int)strtotime('-7 days')));
        //given back
        $this->addRent(begin: -10, forecast: -2)->setDateEnd(date('Y-m-d H:i:s'))->store();

        $notifier = $this->getNotifier();
        $this->assertSame(1, $notifier->sendReminders());
        $this->assertSame(2, $notifier->sendOverdueNotices());
        $this->assertCount(3, $this->mailer->sent);
        $this->assertStringContainsString('is expected back tomorrow', $this->mailer->sent[0]['subject']);
        $this->assertStringContainsString('should have been given back', $this->mailer->sent[1]['subject']);

        $today = date('Y-m-d');
        $this->assertSame($today, substr((string)(new LendRent($this->zdb, (int)$due->getId()))->getDateReminder(), 0, 10));
        $this->assertSame($today, substr((string)(new LendRent($this->zdb, (int)$late->getId()))->getDateOverdueNotice(), 0, 10));
        $this->assertSame($today, substr((string)(new LendRent($this->zdb, (int)$late_again->getId()))->getDateOverdueNotice(), 0, 10));

        //once is enough
        $this->assertSame(0, $notifier->sendReminders());
        $this->assertSame(0, $notifier->sendOverdueNotices());
    }

    /**
     * Command sends reminders, once the instance address is known
     */
    public function testCommand(): void
    {
        $this->addRent(begin: -3, forecast: 1);
        $this->addRent(begin: -10, forecast: -2);
        $command = $this->container->make(Reminders::class, ['basepath' => GALETTE_ROOT]);

        $this->preferences->pref_galette_url = '';
        $tester = new CommandTester($command);
        if (!defined('GALETTE_URI')) {
            $this->assertSame(1, $tester->execute([]));
            $this->assertCount(0, $this->mailer->sent);
        }

        $this->preferences->pref_galette_url = 'https://galette.example.org/';
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('Return reminders sent: 1; late returns notices sent: 1.', $tester->getDisplay());
        $this->assertCount(2, $this->mailer->sent);

        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 0, $this->login));
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('nothing was sent', $tester->getDisplay());
    }

    /**
     * Cron command task sends reminders, and says nothing unless something failed
     */
    public function testTask(): void
    {
        $this->addRent(begin: -3, forecast: 1);
        $this->addRent(begin: -10, forecast: -2);
        $task = $this->container->make(RemindersTask::class, ['sendingHour' => new SendingHour($this->clockAt('10:00'))]);
        $this->assertSame('objectslend:reminders', $task->getName());

        $this->preferences->pref_galette_url = '';
        if (!defined('GALETTE_URI')) {
            $output = new BufferedOutput();
            $this->assertSame(1, $task->run($output));
            $this->assertStringContainsString('instance URL', $output->fetch());
            $this->assertCount(0, $this->mailer->sent);
        }

        $this->preferences->pref_galette_url = 'https://galette.example.org/';
        $output = new BufferedOutput();
        $this->assertSame(0, $task->run($output));
        $this->assertSame('', $output->fetch());
        $this->assertCount(2, $this->mailer->sent);

        //nothing twice, however often cron runs
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $this->assertSame(0, $task->run($output));
        $this->assertStringContainsString('Return reminders sent: 0; late returns notices sent: 0.', $output->fetch());
        $this->assertCount(2, $this->mailer->sent);

        $this->assertTrue($this->preferences->setValue(LendPreferences::NOTIFY_BORROWERS, 0, $this->login));
        $this->assertSame(0, $task->run(new BufferedOutput()));
    }

    /**
     * Cron command task waits for the hour set in preferences
     */
    public function testTaskHour(): void
    {
        $this->addRent(begin: -3, forecast: 1);
        $this->addRent(begin: -10, forecast: -2);
        $this->preferences->pref_galette_url = 'https://galette.example.org/';
        $this->assertSame(8, (new LendPreferences($this->preferences))->getRemindersHour());

        //first cron run after midnight
        $task = $this->container->make(RemindersTask::class, ['sendingHour' => new SendingHour($this->clockAt('00:05'))]);
        $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $this->assertSame(0, $task->run($output));
        $this->assertStringContainsString('not sent before 08:00', $output->fetch());
        $this->assertSame(0, $this->sentCount());

        $task = $this->container->make(RemindersTask::class, ['sendingHour' => new SendingHour($this->clockAt('07:59'))]);
        $output = new BufferedOutput();
        $this->assertSame(0, $task->run($output));
        $this->assertSame('', $output->fetch());
        $this->assertSame(0, $this->sentCount());

        $task = $this->container->make(RemindersTask::class, ['sendingHour' => new SendingHour($this->clockAt('08:00'))]);
        $this->assertSame(0, $task->run(new BufferedOutput()));
        $this->assertSame(2, $this->sentCount());

        //an earlier hour from preferences
        $this->addRent(begin: -2, forecast: 1);
        $this->assertTrue($this->preferences->setValue(LendPreferences::REMINDERS_HOUR, 0, $this->login));
        $task = $this->container->make(RemindersTask::class, ['sendingHour' => new SendingHour($this->clockAt('00:05'))]);
        $this->assertSame(0, $task->run(new BufferedOutput()));
        $this->assertSame(3, $this->sentCount());

        //cron --now does not wait either
        $this->addRent(begin: -1, forecast: 1);
        $this->assertTrue($this->preferences->setValue(LendPreferences::REMINDERS_HOUR, 23, $this->login));
        $hour = new SendingHour($this->clockAt('00:05'));
        $hour->ignore();
        $task = $this->container->make(RemindersTask::class, ['sendingHour' => $hour]);
        $this->assertSame(0, $task->run(new BufferedOutput()));
        $this->assertSame(4, $this->sentCount());

        //the console command does not wait
        $this->addRent(begin: -1, forecast: 1);
        $this->assertTrue($this->preferences->setValue(LendPreferences::REMINDERS_HOUR, 23, $this->login));
        $tester = new CommandTester($this->container->make(Reminders::class, ['basepath' => GALETTE_ROOT]));
        $this->assertSame(0, $tester->execute([]));
        $this->assertSame(5, $this->sentCount());
    }

    /**
     * Get the number of emails sent so far
     */
    private function sentCount(): int
    {
        return count($this->mailer->sent);
    }

    /**
     * Get a clock stopped at a time of today
     *
     * @param string $time Time, as HH:MM
     */
    private function clockAt(string $time): ClockInterface
    {
        $now = new \Safe\DateTimeImmutable('today ' . $time);
        return new readonly class ($now) implements ClockInterface {
            /**
             * Constructor
             *
             * @param \DateTimeImmutable $now Stopped time
             */
            public function __construct(private \DateTimeImmutable $now)
            {
            }

            /**
             * Current point in time
             */
            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
    }
}

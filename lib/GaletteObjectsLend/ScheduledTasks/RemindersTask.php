<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\ScheduledTasks;

use Galette\Core\Preferences;
use Galette\Core\ScheduledTasks\ScheduledTaskInterface;
use GaletteObjectsLend\Notifier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remind borrowers of returns, and tell about late ones, from the cron command
 *
 * Every borrowing is reminded once, and late ones once a week: running it
 * more often than daily sends nothing twice.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class RemindersTask implements ScheduledTaskInterface
{
    /**
     * Constructor
     *
     * @param Notifier    $notifier    Borrowers emails
     * @param Preferences $preferences Preferences
     */
    public function __construct(
        private Notifier $notifier,
        private Preferences $preferences
    ) {
    }

    /**
     * Name
     */
    public function getName(): string
    {
        return 'objectslend:reminders';
    }

    /**
     * Description
     */
    public function getDescription(): string
    {
        return 'Remind borrowers of objects expected back tomorrow, and tell about late ones';
    }

    /**
     * Run the task
     *
     * @param OutputInterface $output Output
     */
    public function run(OutputInterface $output): int
    {
        if (!$this->notifier->isEnabled()) {
            $output->writeln('Emails to borrowers, or emailing, are disabled.', OutputInterface::VERBOSITY_VERBOSE);
            return Command::SUCCESS;
        }

        //emails link to the object page: there is no request to guess the address from
        if (empty($this->preferences->getConfigValue('pref_galette_url'))) {
            $output->writeln(
                'Reminders to borrowers cannot be sent: set the instance URL from the advanced configuration,'
                . ' or define the "GALETTE_URI" constant.'
            );
            return Command::FAILURE;
        }

        $output->writeln(
            sprintf(
                'Return reminders sent: %d; late returns notices sent: %d.',
                $this->notifier->sendReminders(),
                $this->notifier->sendOverdueNotices()
            ),
            OutputInterface::VERBOSITY_VERBOSE
        );
        return Command::SUCCESS;
    }
}

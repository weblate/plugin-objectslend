<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Console;

use DI\Attribute\Inject;
use Galette\Console\Command\AbstractCommand;
use Galette\Core\Preferences;
use GaletteObjectsLend\Notifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Remind borrowers of returns
 *
 * The cron command of Galette runs it too, as RemindersTask, which waits
 * for the hour set in preferences; run by hand, it sends at once.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'objectslend:reminders',
    description: 'Remind borrowers of objects expected back tomorrow, and tell about late ones'
)]
class Reminders extends AbstractCommand
{
    #[Inject]
    protected Preferences $preferences;

    #[Inject]
    protected Notifier $notifier;

    /**
     * Command execution
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->notifier->isEnabled()) {
            $this->io->note('Emails to borrowers, or emailing, are disabled: nothing was sent.');
            return Command::SUCCESS;
        }

        //emails link to the object page: a command line has no request to guess the address from
        if (empty($this->preferences->getConfigValue('pref_galette_url'))) {
            $this->io->error(
                _T('Please set your instance URL from the advanced configuration, or define the "GALETTE_URI" constant.')
            );
            return Command::FAILURE;
        }

        $reminders = $this->notifier->sendReminders();
        $overdue = $this->notifier->sendOverdueNotices();
        $this->io->success(
            sprintf(
                'Return reminders sent: %d; late returns notices sent: %d.',
                $reminders,
                $overdue
            )
        );
        return Command::SUCCESS;
    }
}

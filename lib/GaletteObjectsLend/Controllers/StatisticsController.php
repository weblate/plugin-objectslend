<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\AbstractPluginController;
use Galette\Controllers\Attributes\Route;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Statistics;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Safe\DateTimeImmutable;

/**
 * Lend statistics, for staff
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class StatisticsController extends AbstractPluginController
{
    /**
     * @var array<string,mixed>
     */
    #[Inject("Plugin Galette Objects Lend")]
    protected array $module_info;

    /**
     * Statistics of a period: last twelve months, a year, or all
     *
     * @param Response $response PSR Response
     * @param ?string  $period   Period
     */
    #[Route(
        name: 'objectslend_statistics',
        pattern: '/statistics[/{period:last|all|\d{4}}]'
    )]
    public function statistics(Response $response, ?string $period = null): Response
    {
        $today = new DateTimeImmutable('today');
        $periods = Statistics::getPeriods(Statistics::getFirstDay($this->zdb), $today);
        if ($period === null || !in_array($period, $periods, strict: true)) {
            $period = Statistics::LAST_MONTHS;
        }

        $objects = new Objects(zdb: $this->zdb, preferences: $this->preferences, login: $this->login);
        $this->view->render(
            $response,
            $this->getTemplate('statistics'),
            [
                'page_title' => _T("Lend statistics", "objectslend"),
                'periods' => $periods,
                'period' => $period,
                'stats' => Statistics::load(
                    zdb: $this->zdb,
                    period: $period,
                    locale: $this->i18n->getLongID(noutf: true),
                    today: $today
                ),
                'nb_overdue' => $objects->countOverdue(),
                'require_charts' => true
            ]
        );
        return $response;
    }

    /**
     * Show the period chosen in the search form
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_filter_statistics',
        pattern: '/statistics/filter',
        methods: 'POST'
    )]
    public function filter(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();
        $period = is_array($post) ? ($post['period'] ?? null) : null;
        $periods = Statistics::getPeriods(Statistics::getFirstDay($this->zdb), new DateTimeImmutable('today'));
        if (!in_array($period, $periods, strict: true)) {
            $period = Statistics::LAST_MONTHS;
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_statistics', ['period' => $period]));
    }
}

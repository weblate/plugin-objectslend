<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CsvController as GCsvController;
use Galette\Core\PluginControllerTrait;
use GaletteObjectsLend\Controllers\Crud\ObjectsController;
use GaletteObjectsLend\Filters\ObjectsList;
use GaletteObjectsLend\IO\LendCsv;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Statistics;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Safe\DateTimeImmutable;

/**
 * Objects inventory and borrowings history CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvController extends GCsvController
{
    use PluginControllerTrait;

    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Objects Lend")]
    protected array $module_info;

    /**
     * Export objects of the list, or the selected ones
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_objects_export',
        pattern: '/objects/export/csv'
    )]
    public function exportObjects(Request $request, Response $response): Response
    {
        $filters = $this->session->{$this->getFilterName(ObjectsController::getDefaultFilterName())}
            ?? new ObjectsList($this->preferences);

        $objects = new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );

        $csv = new LendCsv($this->zdb);
        $csv->exportObjects($objects->getObjectsList(as_objects: true, count: false, limit: false));

        return $this->sendResponse(
            request: $request,
            response: $response,
            filepath: $csv->getPath(),
            filename: $csv->getFileName()
        );
    }

    /**
     * Export borrowings that begin in a period, as on statistics page
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param ?string  $period   Period
     */
    #[Route(
        name: 'objectslend_borrowings_export',
        pattern: '/statistics/export/csv[/{period:last|all|\d{4}}]'
    )]
    public function exportBorrowings(Request $request, Response $response, ?string $period = null): Response
    {
        [$from, $to] = Statistics::getBounds(
            period: $period ?? Statistics::LAST_MONTHS,
            first_day: Statistics::getFirstDay($this->zdb, borrowed: false),
            today: new DateTimeImmutable('today')
        );

        $csv = new LendCsv($this->zdb);
        $csv->exportRents($from, $to);

        return $this->sendResponse(
            request: $request,
            response: $response,
            filepath: $csv->getPath(),
            filename: $csv->getFileName()
        );
    }
}

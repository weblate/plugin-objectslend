<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\Controllers\PdfController as GPdfController;
use GaletteObjectsLend\Controllers\Crud\ObjectsController;
use GaletteObjectsLend\LendPreferences;
use GaletteObjectsLend\Filters\ObjectsList;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\IO\PdfObject;
use GaletteObjectsLend\IO\PdfObjects;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Galette objects lend PDF controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class PdfController extends GPdfController
{
    /**
     * Object lends print object
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Object ID
     */
    #[Route(
        name: 'objectslend_object_print',
        pattern: '/object/print/{id:\d+}'
    )]
    public function printObject(Request $request, Response $response, int $id): Response
    {
        $lendsprefs = new LendPreferences($this->preferences);
        $object = (new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            lendsprefs: $lendsprefs
        ))->getWithCurrentRent($id);

        $pdf = $this->factory->make(PdfObject::class, ['lprefs' => $lendsprefs]);
        $pdf->drawCards([$object]);
        return $this->sendResponse($response, $pdf);
    }

    /**
     * Objects lends print objects
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_objects_print',
        pattern: '/objects/print'
    )]
    public function printObjects(Request $request, Response $response): Response
    {
        $lendsprefs = new LendPreferences($this->preferences);

        $filters = clone ($this->session->{$this->getFilterName(ObjectsController::getDefaultFilterName())}
            ?? new ObjectsList($this->preferences));

        if ($filters->orderby !== Objects::ORDERBY_CATEGORY) {
            $filters->orderby = Objects::ORDERBY_CATEGORY;
        }
        $objects = new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            lendsprefs: $lendsprefs,
            filters: $filters
        );
        $list = $objects->getObjectsList(as_objects: true, count: true, limit: false);

        $pdf = $this->factory->make(PdfObjects::class, ['lendsprefs' => $lendsprefs]);

        $pdf->drawList($list);
        return $this->sendResponse($response, $pdf);
    }
}

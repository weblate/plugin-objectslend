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
use Galette\Controllers\PdfController as GPdfController;
use Galette\Core\PluginControllerTrait;
use GaletteObjectsLend\Controllers\Crud\ObjectsController;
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
    use PluginControllerTrait;

    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Objects Lend")]
    protected array $module_info;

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
        $object = (new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login
        ))->getWithCurrentRent($id);

        $pdf = $this->factory->make(PdfObject::class);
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
        $filters = clone ($this->session->{$this->getFilterName(ObjectsController::getDefaultFilterName())}
            ?? new ObjectsList($this->preferences));

        if ($filters->orderby !== Objects::ORDERBY_CATEGORY) {
            $filters->orderby = Objects::ORDERBY_CATEGORY;
        }
        $objects = new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $list = $objects->getObjectsList(as_objects: true, count: true, limit: false);

        $pdf = $this->factory->make(PdfObjects::class);

        $pdf->drawList($list);
        return $this->sendResponse($response, $pdf);
    }
}

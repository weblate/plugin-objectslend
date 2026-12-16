<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendObject;

use function Safe\preg_match_all;

/**
 * PDF controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfController extends GaletteRoutingTestCase
{
    protected int $seed = 20261216182240;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));

        parent::tearDown();
    }

    /**
     * Store an object
     *
     * @param string $name Object name
     */
    private function object(string $name): int
    {
        $object = new LendObject($this->zdb);
        $object->setName($name);
        $object->setActive(active: true);
        $object->store();
        return (int)$object->getId();
    }

    /**
     * Objects list PDF prints the selected objects, as the CSV export
     */
    public function testPrintSelectedObjects(): void
    {
        $ids = [];
        for ($i = 1; $i <= 60; ++$i) {
            $ids[] = $this->object(sprintf('Object %02d', $i));
        }

        $this->logSuperAdmin();
        $all = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects_print'))->getBody();
        $this->assertSame('%PDF', substr($all, 0, 4));
        $this->assertGreaterThan(1, preg_match_all('#/Type\s*/Page\b(?!s)#', $all));

        $response = $this->app->handle(
            $this->createRequest(route_name: 'objectslend_batch-objectslist', method: 'POST')
                ->withParsedBody(['entries_sel' => [(string)$ids[0]], 'print_list' => '1'])
        );
        $this->assertSame(
            $this->routeparser->urlFor('objectslend_objects_print'),
            $response->getHeaderLine('Location')
        );
        $selected = (string)$this->app->handle($this->createRequest(route_name: 'objectslend_objects_print'))->getBody();
        $this->assertSame(1, preg_match_all('#/Type\s*/Page\b(?!s)#', $selected));
    }
}

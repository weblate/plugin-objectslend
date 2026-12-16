<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use Psr\Http\Message\ResponseInterface;

use function Safe\fclose;
use function Safe\fgetcsv;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rewind;
use function Safe\strtotime;

/**
 * CSV exports controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvController extends GaletteRoutingTestCase
{
    protected int $seed = 20261216174512;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();

        $this->zdb->execute($this->zdb->update(LEND_PREFIX . LendObject::TABLE)->set([LendRent::PK => null]));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendRent::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendCategory::TABLE));
        $this->cleanMembers();

        parent::tearDown();
    }

    /**
     * Store an object
     *
     * @param string $name        Object name
     * @param ?int   $category_id Category
     */
    private function object(string $name, ?int $category_id = null): int
    {
        $object = new LendObject($this->zdb);
        $object->setName($name);
        $object->setDescription('<p>Fits <strong>"all"</strong> &amp; more</p><p>Second line</p>');
        $object->setSerialNumber('SN-' . $name);
        $object->setActive(active: true);
        $object->setPrice(80.5);
        if ($category_id !== null) {
            $object->setCategoryId($category_id);
        }
        $object->store();
        return (int)$object->getId();
    }

    /**
     * Store a rent
     *
     * @param int     $object_id Object
     * @param int     $member_id Borrower
     * @param string  $begin     First day
     * @param int     $state     Rent state
     * @param ?string $end       Return day
     */
    private function rent(int $object_id, int $member_id, string $begin, int $state, ?string $end = null): void
    {
        $rent = new LendRent($this->zdb);
        $rent->setObjectId($object_id);
        $rent->setAdherentId($member_id);
        $rent->setDateBegin($begin . ' 10:00:00');
        $rent->setDateForecast(date('Y-m-d', (int)strtotime($begin . ' +3 days')));
        $rent->setComments('Comment, with "quotes"');
        if ($end !== null) {
            $rent->setDateEnd($end . ' 18:00:00');
        }
        $rent->setState($state);
        $rent->store();

        if ($state === LendRent::STATE_ONGOING) {
            $this->zdb->execute(
                $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
                    ->set([LendRent::PK => $rent->getId()])
                    ->where([LendObject::PK => $object_id])
            );
        }
    }

    /**
     * Read CSV lines of a response
     *
     * @param ResponseInterface $response Response
     *
     * @return list<array<?string>>
     */
    private function getLines(ResponseInterface $response): array
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/csv', $response->getHeaderLine('Content-Type'));
        $body = (string)$response->getBody();
        $this->assertSame(\Galette\IO\CsvOut::UTF8_BOM, substr($body, 0, 3));

        $fp = fopen('php://memory', 'r+');
        fwrite($fp, substr($body, 3));
        rewind($fp);
        $lines = [];
        while (($line = fgetcsv($fp, separator: ';', escape: '')) !== false) {
            $lines[] = $line;
        }
        fclose($fp);
        return $lines;
    }

    /**
     * Objects inventory: listed objects, or the selected ones
     */
    public function testExportObjects(): void
    {
        $member = $this->getMemberOne();
        $category = new LendCategory($this->zdb);
        $category->setName('Tools');
        $category->setActive(active: true);
        $category->store();

        $drill = $this->object('Drill', (int)$category->getId());
        $ladder = $this->object('Ladder');
        $this->rent(
            object_id: $drill,
            member_id: (int)$member->id,
            begin: date('Y-m-d', (int)strtotime('-1 day')),
            state: LendRent::STATE_ONGOING
        );

        $this->logSuperAdmin();
        $lines = $this->getLines($this->app->handle($this->createRequest(route_name: 'objectslend_objects_export')));
        $this->assertCount(3, $lines);
        $this->assertSame(['Name', 'Description', 'Category'], array_slice($lines[0], 0, 3));
        $this->assertSame('Borrowed by', $lines[0][13]);

        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            $rows[$line[0]] = $line;
        }
        $this->assertSame("Fits \"all\" & more\nSecond line", $rows['Drill'][1]);
        $this->assertSame('Tools', $rows['Drill'][2]);
        $this->assertSame('SN-Drill', $rows['Drill'][3]);
        $this->assertSame('80.5', $rows['Drill'][5]);
        $this->assertSame('Yes', $rows['Drill'][11]);
        $this->assertSame($member->sname, $rows['Drill'][13]);
        $this->assertNotSame('', $rows['Drill'][14]);
        $this->assertSame('', $rows['Ladder'][2]);
        $this->assertSame('', $rows['Ladder'][13]);

        //selected objects only, from the list batch action
        $response = $this->app->handle(
            $this->createRequest(route_name: 'objectslend_batch-objectslist', method: 'POST')
                ->withParsedBody(['entries_sel' => [(string)$ladder], 'csv_export' => '1'])
        );
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(
            $this->routeparser->urlFor('objectslend_objects_export'),
            $response->getHeaderLine('Location')
        );
        $lines = $this->getLines($this->app->handle($this->createRequest(route_name: 'objectslend_objects_export')));
        $this->assertCount(2, $lines);
        $this->assertSame('Ladder', $lines[1][0]);
    }

    /**
     * Borrowings history: rents beginning in the period, whatever their state
     */
    public function testExportBorrowings(): void
    {
        $member = $this->getMemberOne();
        $category = new LendCategory($this->zdb);
        $category->setName('Tools');
        $category->setActive(active: true);
        $category->store();

        $drill = $this->object('Drill', (int)$category->getId());
        $ladder = $this->object('Ladder');
        $year = (int)date('Y') - 2;
        $this->rent(
            object_id: $drill,
            member_id: (int)$member->id,
            begin: $year . '-03-01',
            state: LendRent::STATE_RETURNED,
            end: $year . '-03-08'
        );
        $this->rent(
            object_id: $ladder,
            member_id: (int)$member->id,
            begin: $year . '-05-10',
            state: LendRent::STATE_CANCELLED
        );
        //another year
        $this->rent(
            object_id: $ladder,
            member_id: (int)$member->id,
            begin: ($year - 1) . '-12-31',
            state: LendRent::STATE_RETURNED,
            end: $year . '-01-02'
        );

        $this->logSuperAdmin();
        $lines = $this->getLines(
            $this->app->handle(
                $this->createRequest(route_name: 'objectslend_borrowings_export', route_args: ['period' => (string)$year])
            )
        );
        $this->assertCount(3, $lines);
        $this->assertSame(
            ['Object', 'Serial number', 'Category', 'Member', 'State', 'Begin', 'Expected return', 'End', 'Comments'],
            $lines[0]
        );
        $this->assertSame(
            ['Drill', 'SN-Drill', 'Tools', $member->sname, 'Returned', $year . '-03-01', $year . '-03-04', $year . '-03-08', 'Comment, with "quotes"'],
            $lines[1]
        );
        $this->assertSame(['Ladder', 'SN-Ladder', '', $member->sname, 'Cancelled'], array_slice($lines[2], 0, 5));
        $this->assertSame('', $lines[2][7]);

        //all of them
        $lines = $this->getLines(
            $this->app->handle(
                $this->createRequest(route_name: 'objectslend_borrowings_export', route_args: ['period' => 'all'])
            )
        );
        $this->assertCount(4, $lines);
        $this->assertSame(($year - 1) . '-12-31', $lines[1][5]);

        //statistics page links to the export of its period
        $body = (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_statistics', route_args: ['period' => (string)$year])
        )->getBody();
        $this->assertStringContainsString(
            'href="' . $this->routeparser->urlFor('objectslend_borrowings_export', ['period' => (string)$year]) . '"',
            $body
        );
    }

    /**
     * Members export nothing
     */
    public function testAccess(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        foreach (['objectslend_objects_export', 'objectslend_borrowings_export'] as $route) {
            $response = $this->app->handle($this->createRequest(route_name: $route));
            $this->assertNotSame(200, $response->getStatusCode(), $route);
            $this->assertNotSame('text/csv', $response->getHeaderLine('Content-Type'), $route);
        }
    }
}

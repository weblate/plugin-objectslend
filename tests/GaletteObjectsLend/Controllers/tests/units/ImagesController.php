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
use GaletteObjectsLend\Entity\ObjectGallery;
use GaletteObjectsLend\Entity\ObjectPicture;
use GaletteObjectsLend\Repository\Objects;
use Slim\Psr7\UploadedFile;

use function Safe\copy;
use function Safe\filesize;
use function Safe\getimagesizefromstring;
use function Safe\glob;
use function Safe\unlink;

/**
 * Objects photos tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ImagesController extends GaletteRoutingTestCase
{
    protected int $seed = 20261216193104;
    protected bool $load_plugins = true;

    private int $object_id;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $object = new LendObject($this->zdb);
        $object->setName('Tent');
        $object->store();
        $this->object_id = (int)$object->getId();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();

        foreach (glob(ObjectPicture::getStorePath() . $this->object_id . '[-_.]*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob(sys_get_temp_dir() . '/objectslend-gallery-*') ?: [] as $file) {
            unlink($file);
        }

        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendObject::TABLE));

        parent::tearDown();
    }

    /**
     * Build an uploaded JPEG, a 800x400 picture
     */
    private function uploadedFile(): UploadedFile
    {
        $source = sys_get_temp_dir() . '/objectslend-gallery-' . uniqid() . '.jpg';
        copy(GALETTE_ROOT . '../tests/fake_image.jpg', $source);

        return new UploadedFile(
            fileNameOrStream: $source,
            name: 'fake_image.jpg',
            type: 'image/jpeg',
            size: (int)filesize($source),
            error: UPLOAD_ERR_OK
        );
    }

    /**
     * Post the object form
     *
     * @param array<string, mixed> $data  Posted values, besides mandatory ones
     * @param UploadedFile[]       $files Other photos
     */
    private function postObject(array $data = [], array $files = []): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(
            route_name: 'objectslend_object_action_edit',
            route_args: ['id' => (string)$this->object_id],
            method: 'POST'
        )
            ->withParsedBody($data + [
                'name' => 'Tent',
                'description' => '',
                'serial' => '',
                'price' => '',
                'rent_price' => '',
                'dimension' => '',
                'weight' => ''
            ])
            ->withUploadedFiles([
                'pictures' => $files !== [] ? $files : [
                    new UploadedFile(fileNameOrStream: '', name: '', size: 0, error: UPLOAD_ERR_NO_FILE)
                ]
            ]);
        $response = $this->app->handle($request);
        $this->assertSame(301, $response->getStatusCode());
    }

    /**
     * Other photos are added, shown, served and removed
     */
    public function testGallery(): void
    {
        $this->postObject(files: [$this->uploadedFile(), $this->uploadedFile()]);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);

        $gallery = new ObjectGallery($this->object_id);
        $this->assertSame([1, 2], array_keys($gallery->getPictures()));
        $this->assertFileExists(ObjectPicture::getStorePath() . $this->object_id . '-2.jpg');
        //the main photo is left alone
        $this->assertFalse((new ObjectPicture($this->object_id))->hasPicture());

        //served from its own address
        $response = $this->app->handle(
            $this->createRequest(
                route_name: 'objectslend_photo',
                route_args: ['type' => 'object', 'mode' => 'thumbnail', 'id' => (string)$this->object_id, 'position' => '2']
            )
        );
        $this->assertSame('image/jpeg', $response->getHeaderLine('Content-Type'));
        $this->assertSame([128, 64], array_slice(getimagesizefromstring((string)$response->getBody()), 0, 2));

        //shown on the object page and in the form
        $object_page = (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object', route_args: ['id' => (string)$this->object_id])
        )->getBody();
        $this->assertStringContainsString('/object/thumbnail/' . $this->object_id . '/2"', $object_page);
        $this->assertStringContainsString('Photo 3 of Tent', $object_page);
        $form = (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object_edit', route_args: ['id' => (string)$this->object_id])
        )->getBody();
        $this->assertStringContainsString('name="del_pictures[]" id="del_pictures_1" value="1"', $form);

        //a removed photo leaves the others where they are; new ones come after
        $this->postObject(['del_pictures' => ['1']], [$this->uploadedFile()]);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        $this->assertSame([2, 3], array_keys((new ObjectGallery($this->object_id))->getPictures()));
        $this->assertFileDoesNotExist(ObjectPicture::getStorePath() . $this->object_id . '-1.jpg');

        //an unknown position is missing, not the main photo
        $missing = new ObjectPicture($this->object_id, 1);
        $this->assertFalse($missing->hasPicture());

        //files go away with the object
        (new Objects($this->zdb, $this->preferences, $this->login))->removeObjects([$this->object_id]);
        $this->assertSame([], glob(ObjectPicture::getStorePath() . $this->object_id . '-*'));
    }

    /**
     * An object has a limited number of other photos
     */
    public function testLimit(): void
    {
        $files = [];
        for ($i = 0; $i <= ObjectGallery::MAX_PICTURES; ++$i) {
            $files[] = $this->uploadedFile();
        }
        $this->postObject(files: $files);
        $this->expectFlashData([
            'error_detected' => ['An object can have up to 8 other photos, some have not been added.']
        ]);

        $gallery = new ObjectGallery($this->object_id);
        $this->assertSame(ObjectGallery::MAX_PICTURES, $gallery->count());
        $this->assertFalse($gallery->canAdd());

        //photos can still be replaced
        $this->logSuperAdmin();
        $form = (string)$this->app->handle(
            $this->createRequest(route_name: 'objectslend_object_edit', route_args: ['id' => (string)$this->object_id])
        )->getBody();
        $this->assertStringContainsString('id="pictures_file"', $form);
        $this->postObject(['del_pictures' => ['8']], [$this->uploadedFile()]);
        $this->expectFlashData(['success_detected' => ['Object has been saved']]);
        //the new one does not take the address of the removed one
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 9], array_keys((new ObjectGallery($this->object_id))->getPictures()));

        //and they go away with the object
        (new LendObject($this->zdb, $this->object_id))->delete();
        $this->assertSame([], glob(ObjectPicture::getStorePath() . $this->object_id . '-*'));
    }
}

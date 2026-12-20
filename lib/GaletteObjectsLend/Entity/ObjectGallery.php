<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity;

use Analog\Analog;
use Galette\Core\Preferences;
use Psr\Http\Message\UploadedFileInterface;

use function Safe\preg_match;
use function Safe\scandir;

/**
 * Other photos of an object, next to its main one
 *
 * Files are stored as {id}-{position}.{ext}; a photo keeps its position, so its address, when
 * others are removed, and one added along with removals does not take the position of a removed one.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ObjectGallery
{
    /** Most other photos an object can have */
    public const int MAX_PICTURES = 8;

    /** @var array<int, ObjectPicture> */
    private array $pictures;

    /** Highest position used so far, removed photos included */
    private int $last = 0;

    /**
     * Default constructor
     *
     * @param int $object_id Object id
     */
    public function __construct(private readonly int $object_id)
    {
    }

    /**
     * Get other photos, by position
     *
     * @return array<int, ObjectPicture>
     */
    public function getPictures(): array
    {
        if (!isset($this->pictures)) {
            $this->pictures = [];
            foreach ($this->getPositions() as $position) {
                $picture = new ObjectPicture($this->object_id, $position);
                if ($picture->hasPicture()) {
                    $this->pictures[$position] = $picture;
                    $this->last = $position;
                }
            }
        }
        return $this->pictures;
    }

    /**
     * Count other photos
     */
    public function count(): int
    {
        return count($this->getPictures());
    }

    /**
     * Whether more photos can be added
     */
    public function canAdd(): bool
    {
        return $this->count() < self::MAX_PICTURES;
    }

    /**
     * Add uploaded photos
     *
     * @param array<string, mixed> $request_files Uploaded files (typically from PSR7 request)
     * @param string               $key           Key to look for in uploaded files
     * @param Preferences          $preferences   Preferences instance
     * @param int                  $maxlength     Maximum size of a photo, in Ko
     *
     * @return string[] Errors
     */
    public function add(array $request_files, string $key, Preferences $preferences, int $maxlength): array
    {
        $files = $request_files[$key] ?? [];
        if (!is_array($files)) {
            $files = [$files];
        }

        $errors = [];
        $skipped = 0;
        foreach ($files as $file) {
            if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (!$this->canAdd()) {
                ++$skipped;
                continue;
            }

            $picture = new ObjectPicture($this->object_id, $this->getNextPosition());
            $picture->setMaxLength($maxlength);
            if ($picture->upload([$key => $file], $key, $preferences)) {
                $this->pictures[$picture->getPosition()] = $picture;
                ksort($this->pictures);
            } else {
                $errors = array_merge($errors, $picture->uploadErrors());
            }
        }

        if ($skipped > 0) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of photos
                _T('An object can have up to %1$d other photos, some have not been added.', 'objectslend'),
                self::MAX_PICTURES
            );
        }

        return $errors;
    }

    /**
     * Remove photos
     *
     * @param int[] $positions Positions of the photos to remove
     */
    public function remove(array $positions): bool
    {
        $pictures = $this->getPictures();
        $removed = true;
        foreach ($positions as $position) {
            if (!isset($pictures[$position])) {
                continue;
            }
            if ($pictures[$position]->delete()) {
                unset($this->pictures[$position]);
            } else {
                Analog::log(
                    'Unable to remove photo #' . $position . ' of object #' . $this->object_id,
                    Analog::ERROR
                );
                $removed = false;
            }
        }
        return $removed;
    }

    /**
     * Remove all other photos, with the object
     */
    public function removeAll(): bool
    {
        return $this->remove(array_keys($this->getPictures()));
    }

    /**
     * Get the position for a new photo
     */
    private function getNextPosition(): int
    {
        $this->getPictures();
        return ++$this->last;
    }

    /**
     * Get positions of the files on disk, sorted
     *
     * @return int[]
     */
    private function getPositions(): array
    {
        $path = ObjectPicture::getStorePath();
        if (!is_dir($path)) {
            return [];
        }

        $positions = [];
        foreach (scandir($path) as $file) {
            if (preg_match('/^' . $this->object_id . '-(\d+)\.(jpg|png|gif|webp)$/', $file, $matches) === 1) {
                $positions[] = (int)$matches[1];
            }
        }
        sort($positions);
        return array_values(array_unique($positions));
    }
}

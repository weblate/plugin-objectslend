<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Analog\Analog;
use DI\Attribute\Inject;
use GaletteObjectsLend\Filters\CategoriesList;
use GaletteObjectsLend\Filters\ObjectsList;
use GaletteObjectsLend\Repository\Categories;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Statistics;
use GaletteObjectsLend\Repository\Rents;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\LendPreferences;
use GaletteObjectsLend\LendException;
use GaletteObjectsLend\LendService;
use GaletteObjectsLend\Notifier;
use Galette\Controllers\Crud\AbstractPluginController;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Repository\Members;
use Galette\Util\Currency;
use Galette\Util\QrCode;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;
use Safe\DateTimeImmutable;

use function Safe\preg_match;

/**
 * Objects controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'objectslend_remove_object',
    pattern: '/object/remove/{id:\d+}',
    handler: 'confirmDelete'
)]
#[Route(
    name: 'objectslend_doremove_object',
    pattern: '/object/remove[/{id:\d+}]',
    methods: 'POST',
    handler: 'delete'
)]
#[Route(
    name: 'objectslend_remove_objects',
    pattern: '/objects/remove',
    handler: 'confirmDelete'
)]
class ObjectsController extends AbstractPluginController
{
    /**
     * @var array<string, mixed>
     */
    #[Inject("Plugin Galette Objects Lend")]
    protected array $module_info;

    #[Inject]
    protected Currency $currency;

    /**
     * Default filter name, used to store filters in session
     */
    public static function getDefaultFilterName(): string
    {
        return 'objects';
    }

    /**
     * Session key of the filters
     */
    private function getFiltersKey(): string
    {
        return $this->getFilterName(self::getDefaultFilterName());
    }

    /**
     * Session key of the chosen objects display
     */
    private function getDisplayKey(): string
    {
        return $this->getFiltersKey() . '_display';
    }

    /**
     * Objects display: cards for members, a table for staff, unless they chose
     *
     * @return string One of 'cards' or 'table'
     */
    private function getDisplay(): string
    {
        $display = $this->session->{$this->getDisplayKey()} ?? null;
        if ($display === 'cards' || $display === 'table') {
            return $display;
        }
        return $this->accessControl->can('objectslend:edit') || $this->accessControl->can('objectslend:lend')
            ? 'table'
            : 'cards';
    }

    /**
     * Get filters from session
     */
    private function getFilters(): ObjectsList
    {
        return $this->session->{$this->getFiltersKey()} ?? new ObjectsList($this->preferences);
    }

    // CRUD - Create

    /**
     * Add page
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_object_add',
        pattern: '/object/add'
    )]
    public function add(Request $request, Response $response): Response
    {
        return $this->edit(request: $request, response: $response, id: null, action: 'add');
    }

    /**
     * Add action
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_object_action_add',
        pattern: '/object/add',
        methods: 'POST'
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        return $this->doEdit(request: $request, response: $response, id: null, action: 'add');
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param Request         $request  PSR Request
     * @param Response        $response PSR Response
     * @param string|null     $option   One of 'page' or 'order'
     * @param int|string|null $value    Value of the option
     */
    #[Route(
        name: 'objectslend_objects',
        pattern: '/objects[/{option:page|order|category|availability}/{value:\d+}]'
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        $filters = $this->getFilters();

        if ($option !== null) {
            switch ($option) {
                case 'page':
                    $filters->current_page = (int)$value;
                    break;
                case 'order':
                    //orders are integers, and compared strictly
                    $filters->orderby = (int)$value;
                    break;
                case 'category':
                    if ($value == 0) {
                        $value = null;
                    }
                    $filters->category_filter = $value;
                    break;
                case 'availability':
                    $filters->availability_filter = $value == 0 ? null : $value;
                    break;
            }
        }

        $lendsprefs = new LendPreferences($this->preferences);
        $objects = new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $list = $objects->getObjectsList(as_objects: true);

        $this->session->{$this->getFiltersKey()} = $filters;

        //assign pagination variables to the template and add pagination links
        $filters->setViewCommonsFilters($this->view);
        $filters->setViewPagination($this->routeparser, $this->view, restricted: false);

        $cat_filters = new CategoriesList($this->preferences);
        $cat_filters->active_filter = Categories::ACTIVE_CATEGORIES; //retrieve only active categories
        $cat_filters->not_empty = true; //retrieve only categories with objects
        //search for categories corresponding to filtered objects, whatever the chosen category
        $objects_filters = clone $filters;
        $objects_filters->category_filter = null;
        $cat_filters->setObjectsFilter($objects_filters);
        $categories = new Categories(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $cat_filters
        );
        $categories_list = $categories->getCategoriesList(as_cat: true, count: false, limit: false);

        //a single category tells nothing, unless other objects have none
        $by_category = count($categories_list) > 1
            || $filters->category_filter !== null
            || (count($categories_list) === 1 && $objects->getCount() > reset($categories_list)->getObjectsNb());

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('objects_list'),
            [
                'page_title' => _T("Objects list", "objectslend"),
                'require_dialog' => true,
                'objects' => $list,
                'nb_objects' => count($list),
                'filled' => Objects::getFilledFields($list),
                'filters' => $filters,
                'lendsprefs' => $lendsprefs->toArray(),
                'olendsprefs' => $lendsprefs,
                'time' => time(),
                'module_id' => $this->getModuleId(),
                'categories' => $categories_list,
                'by_category' => $by_category,
                'display' => $this->getDisplay(),
                'nb_overdue' => $this->accessControl->can('objectslend:lend') ? $objects->countOverdue() : 0
            ]
        );
        return $response;
    }

    /**
     * Objects not returned on time, from their own menu entry
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_objects_overdue',
        pattern: '/objects/overdue'
    )]
    public function overdue(Request $request, Response $response): Response
    {
        //a route of its own, or the objects list menu entry would be highlighted as well
        return $this->list(request: $request, response: $response, option: 'availability', value: Objects::AVAILABILITY_OVERDUE);
    }

    /**
     * Filtering
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_filter_objects',
        pattern: '/objects/filter',
        methods: 'POST'
    )]
    public function filter(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();
        $filters = $this->getFilters();

        //reintialize filters
        if (isset($post['clear_filter'])) {
            $filters->reinit();
        } else {
            //string to filter
            if (isset($post['filter_str'])) { //filter search string
                $filters->filter_str = $post['filter_str'];
            }
            //field to search into
            if (isset($post['field_filter'])) {
                $filters->field_filter = $post['field_filter'];
            }
            //category, empty for all
            if (isset($post['category_filter'])) {
                $filters->category_filter = $post['category_filter'] === '' ? null : $post['category_filter'];
            }
            //availability, empty for all
            if (isset($post['availability_filter'])) {
                $filters->availability_filter = $post['availability_filter'] === '' ? null : $post['availability_filter'];
            }
            //activity to filter
            if (isset($post['active_filter'])) {
                if (is_numeric($post['active_filter'])) {
                    $filters->active_filter = $post['active_filter'];
                }
            }
            //number of rows to show
            if (isset($post['nbshow'])) {
                $filters->show = $post['nbshow'];
            }
        }

        $this->session->{$this->getFiltersKey()} = $filters;

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
    }

    /**
     * Switch objects display between cards and a table
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param string   $display  One of 'cards' or 'table'
     */
    #[Route(
        name: 'objectslend_objects_display',
        pattern: '/objects/display/{display:cards|table}'
    )]
    public function display(Request $request, Response $response, string $display): Response
    {
        $this->session->{$this->getDisplayKey()} = $display;

        return $response
            ->withStatus(302)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
    }

    /**
     * Object page: details, days taken, history and actions
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param Notifier $notifier Emails to borrowers
     * @param int      $id       Object id
     */
    #[Route(
        name: 'objectslend_object',
        pattern: '/object/{id:\d+}'
    )]
    public function show(Request $request, Response $response, Notifier $notifier, int $id): Response
    {
        $lendsprefs = new LendPreferences($this->preferences);
        $service = $this->getLendService($lendsprefs);
        $object = $service->getObject($id);

        if ($object->getId() === null || (!$object->isActive() && !$this->accessControl->can('objectslend:edit'))) {
            $this->flash->addMessage(
                'error_detected',
                _T("This object does not exist.", "objectslend")
            );

            return $response
                ->withStatus(302)
                ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
        }

        $can_lend = $this->accessControl->can('objectslend:lend');
        $calendar = $service->getCalendar($object, $this->i18n->getLongID(noutf: true));
        $month = $request->getQueryParams()['month'] ?? null;
        $month = $calendar->getFirstMonth(is_string($month) ? $month : null);
        $url = $this->getObjectUrl($object);
        $params = [
            'page_title' => $object->getName(),
            'object' => $object,
            'lendsprefs' => $lendsprefs->toArray(),
            'olendsprefs' => $lendsprefs,
            'module_id' => $this->getModuleId(),
            'can_take' => $service->canTake() && $service->isAvailable($object),
            'can_reserve' => $service->canTake() && $service->isReservable($object),
            'can_give_back' => $service->isLent($object) && $service->canGiveBack($object),
            //who borrowed and reserved objects is for staff only
            'can_lend' => $can_lend,
            'rents' => $can_lend ? (new Rents($this->zdb))->getForObject($id) : [],
            //staff may tell the borrower of a late object
            'late_rent' => $can_lend && $object->isOverdue() && $object->getRentId() !== null
                ? new LendRent($this->zdb, $object->getRentId())
                : null,
            'can_notify' => $notifier->isEnabled(),
            //how much the object is used, as on the statistics page
            'statistics' => $can_lend
                ? Statistics::load(
                    zdb: $this->zdb,
                    period: Statistics::LAST_MONTHS,
                    locale: $this->i18n->getLongID(noutf: true),
                    object: $id
                )
                : null,
            'busy_periods' => $service->getBusyPeriods($object),
            //as on the object card in PDF, to open the page from a label on the object
            'qrcode' => new QrCode(
                data: $url,
                label: $object->getName(),
                url: $url
            ),
            'calendar' => [
                'months' => $calendar->getMonths($month),
                'weekdays' => $calendar->getWeekDays(),
                'previous' => $calendar->getPreviousMonth($month),
                'next' => $calendar->getNextMonth($month)
            ]
        ];

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('object'),
            $params
        );
        return $response;
    }

    /**
     * Batch actions handler
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_batch-objectslist',
        pattern: '/objects/batch',
        methods: 'POST'
    )]
    public function handleBatch(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();

        $selected = Objects::filterIds((array)($post['entries_sel'] ?? []));
        if ($selected !== []) {
            $filters = $this->getFilters();

            $filters->selected = $selected;
            $this->session->{$this->getFiltersKey()} = $filters;

            if (isset($post['delete'])) {
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('objectslend_remove_objects'));
            }

            if (isset($post['print_list'])) {
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects_print'));
            }

            if (isset($post['csv_export'])) {
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects_export'));
            }

            throw new \RuntimeException('Does not know what to batch :(');
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("No object was selected, please check at least one.", "objectslend")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int|null $id       Object id
     * @param string   $action   Action
     */
    #[Route(
        name: 'objectslend_object_edit',
        pattern: '/object/edit/{id:\d+}'
    )]
    public function edit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        //current rent is shown along with the object
        $object = $id === null
            ? new LendObject($this->zdb)
            : (new Objects(zdb: $this->zdb, preferences: $this->preferences, login: $this->login))->getWithCurrentRent($id);
        //values posted before an error
        $data = $this->pullFormValues('objectslend_object_' . ($object->getId() ?? 'new'));
        if ($data !== null) {
            $this->fillObject($object, $data);
        }

        $categories = new Categories($this->zdb, $this->preferences, $this->login);
        $categories_list = $categories->getCategoriesList(as_cat: true);

        if ($object->getId() !== null) {
            $title = _T("Edit object", "objectslend");
        } else {
            $title = _T("New object", "objectslend");
        }

        $lendsprefs = new LendPreferences($this->preferences);
        $params = [
            'page_title'    => $title,
            'object'        => $object,
            'rents'         => $object->getId() !== null ? (new Rents($this->zdb))->getForObject($object->getId()) : [],
            'time'          => time(),
            'action'        => $action,
            'lendsprefs'    => $lendsprefs->toArray(),
            'olendsprefs'   => $lendsprefs,
            'categories'    => $categories_list,
            'locations'     => $this->getEditLocations($object, $lendsprefs),
            'picture'       => $object->getPicture(),
            'html_editor'   => true
        ];

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('objects_edit'),
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param null|int $id       Object id for edit
     * @param string   $action   Either add or edit
     */
    #[Route(
        name: 'objectslend_object_action_edit',
        pattern: '/object/edit/{id:\d+}',
        methods: 'POST'
    )]
    public function doEdit(Request $request, Response $response, ?int $id = null, string $action = 'edit'): Response
    {
        $post = $request->getParsedBody();

        $object = new LendObject($this->zdb, $id);
        $error_detected = $this->fillObject($object, $post);

        $stored = false;
        if ($error_detected === []) {
            try {
                $object->store();
                $stored = true;
            } catch (Throwable $e) {
                Analog::log(
                    'Unable to store object #' . $object->getId() . ' | ' . $e->getMessage(),
                    Analog::ERROR
                );
                $error_detected[] = _T("Something went wrong saving object :(", "objectslend");
            }
        }

        if ($stored) {
            // picture upload
            $object->getPicture()->setMaxLength((new LendPreferences($this->preferences))->getUploadSize());
            if (!$object->getPicture()->upload($request->getUploadedFiles(), 'picture', $this->preferences)) {
                $error_detected = $object->getPicture()->uploadErrors();
            }

            if (isset($post['del_picture'])) {
                if (!$object->getPicture()->delete()) {
                    $error_detected[] = _T("Delete failed", "objectslend");
                    Analog::log(
                        'Unable to delete picture for object #' . $object->getId(),
                        Analog::ERROR
                    );
                }
            }

            // other photos: removed first, to make room for new ones
            $gallery = $object->getGallery() ?? throw new \LogicException('Stored object has no id.');
            $del_pictures = array_map(intval(...), (array)($post['del_pictures'] ?? []));
            if ($del_pictures !== [] && !$gallery->remove($del_pictures)) {
                $error_detected[] = _T("Delete failed", "objectslend");
            }
            $error_detected = array_merge(
                $error_detected,
                $gallery->add(
                    request_files: $request->getUploadedFiles(),
                    key: 'pictures',
                    preferences: $this->preferences,
                    maxlength: (new LendPreferences($this->preferences))->getUploadSize()
                )
            );
        }

        if (count($error_detected)) {
            $this->keepFormValues('objectslend_object_' . ($object->getId() ?? 'new'), $post);
            foreach ($error_detected as $error) {
                $this->flash->addMessage(
                    'error_detected',
                    $error
                );
            }

            //object may have been stored before the error
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $object->getId() === null
                        ? $this->routeparser->urlFor('objectslend_object_add')
                        : $this->routeparser->urlFor('objectslend_object_edit', ['id' => (string)$object->getId()])
                );
        } else {
            //redirect to objects list
            $this->flash->addMessage(
                'success_detected',
                _T("Object has been saved", "objectslend")
            );

            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('objectslend_objects')
                );
        }
    }

    /**
     * Locations an object can be stored in: active ones, and its current one
     *
     * @param LendObject      $object     Object
     * @param LendPreferences $lendsprefs Plugin preferences
     *
     * @return LendLocation[]
     */
    private function getEditLocations(LendObject $object, LendPreferences $lendsprefs): array
    {
        $locations = $this->getLendService($lendsprefs)->getLocations();
        $current = $object->getLocationId();
        if ($current !== null && !in_array($current, array_map(fn($location) => $location->getId(), $locations), strict: true)) {
            $locations[] = new LendLocation($this->zdb, $current);
        }
        return $locations;
    }

    /**
     * Fill object from posted values
     *
     * @param LendObject          $object Object
     * @param array<string,mixed> $post   Posted values
     *
     * @return list<string> Errors
     */
    private function fillObject(LendObject $object, array $post): array
    {
        $errors = [];
        $object
            ->setName($post['name'])
            ->setDescription($post['description'])
            //TODO: check if category do exits?
            ->setCategoryId(empty($post['category_id']) ? null : (int)$post['category_id'])
            ->setSerialNumber($post['serial'])
            ->setPricePerDay(($post['price_per_day'] ?? false) == true)
            ->setDimension($post['dimension'])
            ->setLocationId(empty($post['location_id']) ? null : (int)$post['location_id'])
            ->setInMaintenance(($post['in_maintenance'] ?? false) == true)
            ->setActive(($post['is_active'] ?? false) == true);
        $object
            ->setPrice($this->readPrice($post['price'] ?? null, $object->getPrice(), $errors))
            ->setRentPrice($this->readPrice($post['rent_price'] ?? null, $object->getRentPrice(), $errors))
            ->setDeposit($this->readPrice($post['deposit'] ?? null, $object->getDeposit(), $errors));
        if ($post['weight'] != '') {
            //FIXME: better format handler
            $object->setWeight((float)str_replace(' ', '', str_replace(',', '.', $post['weight'])));
        }

        //the same error may come from several amounts
        return array_values(array_unique($errors));
    }

    /**
     * Read and check a posted price of an object
     *
     * @param ?string      $posted  Posted price; none once emptied, unchanged if not posted
     * @param float        $current Current price
     * @param list<string> $errors  Errors, completed if the price is not valid
     */
    private function readPrice(?string $posted, float $current, array &$errors): float
    {
        if ($posted === null) {
            return $current;
        }
        if (trim($posted) === '') {
            return 0.0;
        }

        $price = $this->readAmount($posted);
        $error = $price === null
            ? _T('Amount must be a positive number')
            : $this->currency->checkDecimals($price, $current);
        if ($error !== null) {
            $errors[] = $error;
        }
        return $price ?? $current;
    }

    /**
     * Read a posted amount
     *
     * @param string $amount Posted amount, possibly with spaces and a comma
     *
     * @return ?float Null if it is not a positive number
     */
    private function readAmount(string $amount): ?float
    {
        $amount = str_replace([' ', "\u{a0}", "\u{202f}", ','], ['', '', '', '.'], trim($amount));
        return preg_match('/^(\d+\.?\d*|\.\d+)$/', $amount) === 1 ? (float)$amount : null;
    }

    /**
     * Read the amount to pay for a borrowing
     *
     * @param array<string,mixed> $post Posted values
     *
     * @return ?float Null if none is posted
     *
     * @throws LendException
     */
    private function readPostedAmount(array $post): ?float
    {
        if (($post['amount'] ?? '') === '') {
            return null;
        }
        return $this->readAmount($post['amount'])
            ?? throw new LendException(_T('Amount must be a positive number'));
    }

    /**
     * Get the reservation being picked up from the borrow page, if any
     *
     * @param Request     $request PSR Request
     * @param LendService $service Lend service
     * @param LendObject  $object  Object
     */
    private function getPickedUp(Request $request, LendService $service, LendObject $object): ?LendRent
    {
        $reservation_id = $request->getQueryParams()['reservation'] ?? null;
        if (is_numeric($reservation_id)) {
            $reservation = new LendRent($this->zdb, (int)$reservation_id);
            if (
                $reservation->getObjectId() === $object->getId()
                && $reservation->isPickupDay()
                //members only pick their own reservations up
                && ($this->accessControl->can('objectslend:lend') || $reservation->getAdherentId() === $this->login->id)
            ) {
                return $reservation;
            }
        }
        //members asking staff can only borrow what has been accepted
        return $service->mustRequest() ? $service->getPickup($object, (int)$this->login->id) : null;
    }

    /**
     * Clone confirmation page
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Object id to clone
     */
    #[Route(
        name: 'objectslend_object_clone',
        pattern: '/object/clone/{id:\d+}'
    )]
    public function confirmClone(Request $request, Response $response, int $id): Response
    {
        $object = new LendObject($this->zdb, $id);

        $this->view->render(
            $response,
            $this->getTemplate('clone_object'),
            [
                'page_title' => _T('Duplicate object', 'objectslend'),
                'object' => $object
            ]
        );
        return $response;
    }

    /**
     * Clone action
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Object id for edit
     */
    #[Route(
        name: 'objectslend_object_doclone',
        pattern: '/object/clone/{id:\d+}',
        methods: 'POST'
    )]
    public function doClone(Request $request, Response $response, int $id): Response
    {
        $object = new LendObject($this->zdb, $id);

        try {
            $object->clone();
            $cloned = true;
        } catch (Throwable $e) {
            Analog::log(
                'Unable to clone object #' . $id . ' | ' . $e->getMessage(),
                Analog::ERROR
            );
            $cloned = false;
        }

        if ($cloned) {
            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    //TRANS: %1$d is the identifier of the original object
                    _T('Successfully cloned from #%1$d.<br/>You can now edit it.', 'objectslend'),
                    $id
                )
            );
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T('An error occurred cloning object :(', 'objectslend')
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor(
                    'objectslend_object_edit',
                    ['id' => (string)$object->getId()]
                )
            );
    }

    /**
     * Absolute URL of an object page
     *
     * @param LendObject $object Object
     */
    private function getObjectUrl(LendObject $object): string
    {
        return $this->preferences->getURL()
            . $this->routeparser->urlFor('objectslend_object', ['id' => (string)$object->getId()]);
    }

    /**
     * Objects lends lend page
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param string   $action   Action (either 'take' or 'return')
     * @param int      $id       Objects ID
     */
    #[Route(
        name: 'objectslend_object_take',
        pattern: '/object/{action:take|return}/{id:\d+}'
    )]
    public function lend(Request $request, Response $response, string $action, int $id): Response
    {
        $lendsprefs = new LendPreferences($this->preferences);

        $params = [
            'page_title'    => (
                $action == 'take'
                ? _T("Borrow an object", "objectslend")
                : _T("Return a borrowed object", "objectslend")
            ),
            'time'          => time(),
            'lendsprefs'    => $lendsprefs->toArray(),
            'olendsprefs'   => $lendsprefs,
            'terms'         => $lendsprefs->getTerms(),
            'ajax'          => $this->isAjax($request),
            //who borrowed the object is for staff only
            'can_lend'      => $this->accessControl->can('objectslend:lend'),
            'takeorgive'    => $action,
            'adh_selected'  => ($this->login->isSuperadmin() ? null : $this->login->id),
            'contribution'  => $this->factory->make(Contribution::class)

        ];

        $service = $this->getLendService($lendsprefs);
        $object = $service->getObject($id);
        $params['object'] = $object;
        $params['last_rent'] = $object->getRentId() !== null ? new LendRent($this->zdb, $object->getRentId()) : null;
        $params['locations'] = $action == 'take' ? [] : $this->getEditLocations($object, $lendsprefs);

        if ($action == 'take') {
            if (!$service->canTake()) {
                Analog::log(
                    'Trying to borrow an object without appropriate rights! (Object '
                    . $id . ', user ' . $this->login->login . ')',
                    Analog::WARNING
                );

                //redirect to objects list
                $this->flash->addMessage(
                    'error_detected',
                    _T("You do not have rights to borrow objects!", "objectslend")
                );

                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_objects')
                    );
            }

            // members
            $m = $this->factory->make(Members::class);
            $members = $m->getDropdownMembers(
                ($this->login->isSuperadmin() ? null : $this->login->id)
            );

            $params['members'] = [
                'filters'   => $m->getFilters(),
                'count'     => $m->getCount()
            ];

            if (count($members)) {
                $params['members']['list'] = $members;
            }
            $params['require_calendar'] = true;

            if (!$service->isReservable($object)) {
                //redirect to objects list
                $this->flash->addMessage(
                    'warning_detected',
                    sprintf(
                        //TRANS: %1$s is the object name
                        _T('%1$s is currently not available', 'objectslend'),
                        $object->getName()
                    )
                );

                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_objects')
                    );
            }

            //rent days include the first one
            $days = max(1, $service->getDefaultRentDays($object));

            //a reservation being picked up is not in the way
            $reservation = $this->getPickedUp($request, $service, $object);

            if ($reservation !== null) {
                //picked up after its first day, it is paid from today
                $date_begin = new DateTimeImmutable('today');
                $date_forecast = new DateTimeImmutable($reservation->getRawDateForecast() ?? 'today');
                $days = (int)$date_begin->diff($date_forecast)->days + 1;
                $params['adh_selected'] = $reservation->getAdherentId();
            } else {
                $date_begin = new DateTimeImmutable($service->getFirstFreeDay($object, $days));
                $date_forecast = $date_begin->modify('+' . ($days - 1) . ' days');
            }
            $params['reservation'] = $reservation;
            $calendar = $service->getCalendar($object, $this->i18n->getLongID(noutf: true), $reservation?->getId());
            $params['busy_days'] = $calendar->getBusyDays();
            $params['available_now'] = $service->isAvailable($object);
            $params['date_begin'] = $date_begin->format(__('Y-m-d'));
            $params['date_forecast'] = $date_forecast->format(__('Y-m-d'));
            $params['rent_days'] = $days;
            $params['must_request'] = $reservation === null && $service->mustRequest();
            //other days than the ones of an accepted request have to be requested too
            $params['request_later'] = $service->mustRequest();
            $params['amount'] = $service->getAmount($object, $days);
            $params['currency'] = $this->currency;
        } else {
            if (!$service->canGiveBack($object)) {
                Analog::log(
                    'Trying to return an object without appropriate rights! (Object '
                    . $id . ', user ' . $this->login->login . ')',
                    Analog::WARNING
                );

                //redirect to objects list
                $this->flash->addMessage(
                    'error_detected',
                    _T("You do not have rights to return objects!", "objectslend")
                );

                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_objects')
                    );
            }

            if (!$service->isLent($object)) {
                $this->flash->addMessage(
                    'warning_detected',
                    _T("This object cannot be returned.", "objectslend")
                );

                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_objects')
                    );
            }
        }

        // display page
        $this->view->render(
            $response,
            $this->getTemplate('take_object'),
            $params
        );
        return $response;
    }

    /**
     * Objects lends take action
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param Notifier $notifier Emails to borrowers
     * @param int      $id       Objects ID
     */
    #[Route(
        name: 'objectslend_object_dotake',
        pattern: '/object/take/{id:\d+}',
        methods: 'POST'
    )]
    public function doTake(Request $request, Response $response, Notifier $notifier, int $id): Response
    {
        $post = $request->getParsedBody();

        //terms are accepted in the form, which does not let it be sent without
        if (
            (new LendPreferences($this->preferences))->getTerms() !== ''
            && empty($post['agreement'])
        ) {
            $this->flash->addMessage(
                'error_detected',
                _T("You must accept the terms to borrow an object.", "objectslend")
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$id])
                );
        }

        $service = $this->getLendService();
        $object = $service->getObject($id);
        $member_id = empty($post[Adherent::PK]) ? null : (int)$post[Adherent::PK];

        $date_begin = trim($post['date_begin'] ?? '');

        $later = $date_begin !== '' && !in_array($date_begin, [date('Y-m-d'), date(__('Y-m-d'))], strict: true);

        //staff accept members requests first; an accepted one is picked up as a reservation
        if ($service->mustRequest() && ($later || $service->getPickup($object, (int)$this->login->id) === null)) {
            try {
                $rent = $service->request(
                    object: $object,
                    date_begin: $date_begin,
                    date_forecast: $post['expected_return'] ?? ''
                );
            } catch (LendException $e) {
                $this->flash->addMessage('error_detected', $e->getMessage());
                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$id])
                    );
            }

            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    //TRANS: %1$s is the object name, %2$s and %3$s are dates
                    _T('Your request to borrow %1$s from %2$s to %3$s has been sent: you will be told once staff have answered.', 'objectslend'),
                    $object->getName(),
                    $rent->getDayBegin(),
                    $rent->getDateForecast()
                )
            );
            return $this->lendResponse($request, $response);
        }

        //borrowing starts later: reserve it
        if ($later) {
            try {
                $rent = $service->reserve(
                    object: $object,
                    date_begin: $date_begin,
                    date_forecast: $post['expected_return'] ?? '',
                    member_id: $member_id
                );
            } catch (LendException $e) {
                $this->flash->addMessage('error_detected', $e->getMessage());
                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$id])
                    );
            }

            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    //TRANS: %1$s is the object name, %2$s and %3$s are dates
                    _T('%1$s is reserved from %2$s to %3$s.', 'objectslend'),
                    $object->getName(),
                    $rent->getDayBegin(),
                    $rent->getDateForecast()
                )
            );
            $this->flashNotified($notifier->notify(Notifier::TEXT_RESERVED, $rent, $object));
            return $this->lendResponse($request, $response);
        }

        $rent = null;
        try {
            $contribution = $service->take(
                object: $object,
                date_forecast: $post['expected_return'] ?? null,
                member_id: $member_id,
                amount: $this->readPostedAmount($post),
                payment_type: empty($post['payment_type']) ? null : (int)$post['payment_type'],
                rent: $rent
            );
        } catch (LendException $e) {
            $this->flash->addMessage('error_detected', $e->getMessage());
            //back to the borrow page, to choose other days
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $service->canTake()
                        ? $this->routeparser->urlFor('objectslend_object_take', ['action' => 'take', 'id' => (string)$id])
                        : $this->routeparser->urlFor('objectslend_objects')
                );
        }

        if ($contribution !== null) {
            $this->flash->addMessage(
                'success_detected',
                _T('Contribution has been successfully stored')
            );
        }

        $this->flash->addMessage(
            'success_detected',
            sprintf(
                //TRANS: %1$s is the object name
                _T('You have just borrowed %1$s :)', 'objectslend'),
                $object->getName()
            )
        );

        if ($rent !== null) {
            $this->flashNotified($notifier->notify(Notifier::TEXT_TAKEN, $rent, $object));
        }

        return $this->lendResponse($request, $response);
    }

    /**
     * Tell an email has been sent to the borrower
     *
     * @param bool $sent Whether it has been
     */
    private function flashNotified(bool $sent): void
    {
        if ($sent) {
            $this->flash->addMessage(
                'success_detected',
                _T("An email has been sent to the borrower.", "objectslend")
            );
        }
    }

    /**
     * Tell the borrower of a late object, now
     *
     * @param Response $response PSR Response
     * @param Notifier $notifier Emails to borrowers
     * @param int      $id       Object ID
     */
    #[Route(
        name: 'objectslend_object_donotify',
        pattern: '/object/notify/{id:\d+}',
        methods: 'POST'
    )]
    public function doNotify(Response $response, Notifier $notifier, int $id): Response
    {
        $object = $this->getLendService()->getObject($id);
        if (
            $object->isOverdue()
            && $object->getRentId() !== null
            && $notifier->notifyOverdue(new LendRent($this->zdb, $object->getRentId()))
        ) {
            $this->flash->addMessage(
                'success_detected',
                _T("A late return notice has been sent to the borrower.", "objectslend")
            );
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("The late return notice has not been sent.", "objectslend")
            );
        }

        return $response
            ->withStatus(302)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_object', ['id' => (string)$id]));
    }

    /**
     * Objects lends return action
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Objects ID
     */
    #[Route(
        name: 'objectslend_object_doreturn',
        pattern: '/object/return/{id:\d+}',
        methods: 'POST'
    )]
    public function doReturn(Request $request, Response $response, int $id): Response
    {
        $post = $request->getParsedBody();
        $service = $this->getLendService();
        $object = $service->getObject($id);

        try {
            $service->giveBack(
                object: $object,
                location_id: empty($post['location_id']) ? null : (int)$post['location_id'],
                comments: trim($post['comments'] ?? '')
            );
        } catch (LendException $e) {
            $this->flash->addMessage('error_detected', $e->getMessage());
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
        }

        $this->flash->addMessage(
            'success_detected',
            sprintf(
                //TRANS: %1$s is the object name
                _T('%1$s has been returned :)', 'objectslend'),
                $object->getName()
            )
        );

        return $this->lendResponse($request, $response);
    }

    /**
     * Response after a successful take or return
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    private function lendResponse(Request $request, Response $response): Response
    {
        $post = $request->getParsedBody();
        if ($this->isAjax($request) || ($post['mode'] ?? '') == 'ajax') {
            return $this->withJson(
                $response,
                [
                    'success'   => 'true'
                ]
            );
        }

        //back to the borrowings page the object was returned from
        if (is_numeric($post['borrowings_of'] ?? null)) {
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('objectslend_member_borrowings', ['id' => (string)(int)$post['borrowings_of']])
                );
        }

        return $response
            ->withStatus(301)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor('objectslend_objects')
            );
    }

    /**
     * Get lend service
     *
     * @param ?LendPreferences $lendsprefs Plugin preferences, loaded if not provided
     */
    private function getLendService(?LendPreferences $lendsprefs = null): LendService
    {
        return $this->factory->make(
            LendService::class,
            ['lendsprefs' => $lendsprefs ?? new LendPreferences($this->preferences)]
        );
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('objectslend_objects');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'objectslend_doremove_object',
            $args
        );
    }

    /**
     * Get ID to remove
     *
     * In simple cases, we get the ID in the route arguments; but for
     * batchs, it should be found elsewhere.
     * In post values, we look for id key, as well as all {sthing}_sel keys (like members_sel or contrib_sel)
     *
     * @param array<string,mixed>  $args Request arguments
     * @param ?array<string,mixed> $post POST values
     *
     * @return null|int|int[]
     */
    protected function getIdsToRemove(array &$args, ?array $post): array|int|null
    {
        if (isset($args['id'])) {
            return (int)$args['id'];
        } else {
            $filters = $this->getFilters();
            return $filters->selected;
        }
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        if (isset($args['id'])) {
            //one object removal
            $object = new LendObject($this->zdb, (int)$args['id']);
            return sprintf(
                _T('Remove object %1$s', 'objectslend'),
                $object->getName()
            );
        } else {
            //batch objects removal
            $filters = $this->getFilters();
            return sprintf(
                //TRANS: %1$d is the number of objects
                _T('You are about to remove %1$d objects.', 'objectslend'),
                count($filters->selected)
            );
        }
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $filters = $this->getFilters();
        $objects = new Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );

        $ids = Objects::filterIds((array)($post['id'] ?? []));
        if ($ids === []) {
            $this->flash->addMessage(
                'error_detected',
                _T("No object was selected, please check at least one.", "objectslend")
            );
            return false;
        }

        try {
            $objects->removeObjects($ids);
        } catch (Throwable $e) {
            Analog::log(
                'Unable to remove objects #' . implode(', #', $ids) . ' | ' . $e->getMessage(),
                Analog::ERROR
            );
            $this->flash->addMessage('error_detected', _T('An error occurred trying to delete :('));
            return false;
        }
        unset($this->session->{$this->getFiltersKey()});
        return true;
    }

    // /CRUD - Delete
    // /CRUD
}

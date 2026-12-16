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
use Galette\Entity\Adherent;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\LendException;
use GaletteObjectsLend\LendPreferences;
use GaletteObjectsLend\LendService;
use GaletteObjectsLend\Notifier;
use GaletteObjectsLend\Repository\Objects;
use GaletteObjectsLend\Repository\Rents;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Objects a member holds and has borrowed, and requests staff accept
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class BorrowingsController extends AbstractPluginController
{
    /**
     * @var array<string,mixed>
     */
    #[Inject("Plugin Galette Objects Lend")]
    protected array $module_info;

    /**
     * Borrowings of a member: members see their own, staff lending objects any
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Member ID
     */
    #[Route(
        name: 'objectslend_member_borrowings',
        pattern: '/member/{id:\d+}/borrowings'
    )]
    public function borrowings(Request $request, Response $response, int $id): Response
    {
        $member = $this->factory->make(Adherent::class, ['args' => $id, 'deps' => false]);
        $own = $this->login->id !== null && (int)$this->login->id === $id;
        if ($member->id === null || (!$own && !$this->accessControl->can('objectslend:lend'))) {
            $this->flash->addMessage('error_detected', _T("You do not have permission for requested URL."));
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
        }

        $service = $this->getLendService();
        $objects = (new Objects(zdb: $this->zdb, preferences: $this->preferences, login: $this->login))
            ->getBorrowedBy($id);

        $returnable = [];
        foreach ($objects as $object) {
            $returnable[$object->getId()] = $service->canGiveBack($object);
        }

        //reservations can be picked up from their first day, once the object is back
        $reservations = (new Rents($this->zdb))->getReservedBy($id);
        $cancellable = [];
        $pickup = [];
        foreach ($reservations as $reservation) {
            $cancellable[$reservation->getId()] = $service->canCancel($reservation);
            $pickup[$reservation->getId()] = $reservation->isPickupDay()
                && $service->canTake()
                && $service->isAvailable($service->getObject((int)$reservation->getObjectId()));
        }

        $this->view->render(
            $response,
            $this->getTemplate('borrowings'),
            [
                'page_title' => $own
                    ? _T("My borrowings", "objectslend")
                    : sprintf(_T("Borrowings of %1\$s", "objectslend"), $member->sfullname),
                'member' => $member,
                'own' => $own,
                'objects' => $objects,
                'returnable' => $returnable,
                //staff choose where returned objects are stored, on the return page
                'quick_return' => !$this->accessControl->can('objectslend:lend'),
                'reservations' => $reservations,
                'cancellable' => $cancellable,
                'pickup' => $pickup,
                'returned' => (new Rents($this->zdb))->getReturnedBy($id)
            ]
        );
        return $response;
    }

    /**
     * Cancel a reservation, then go back to its member borrowings
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param int      $id       Reservation ID
     */
    #[Route(
        name: 'objectslend_reservation_docancel',
        pattern: '/reservation/{id:\d+}/cancel',
        methods: 'POST'
    )]
    public function doCancel(Request $request, Response $response, int $id): Response
    {
        $rent = new LendRent($this->zdb, $id);
        $requested = $rent->isRequested();
        try {
            $this->getLendService()->cancel($rent);
        } catch (LendException $e) {
            $this->flash->addMessage('error_detected', $e->getMessage());
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('objectslend_objects'));
        }

        $object = $this->getLendService()->getObject((int)$rent->getObjectId());
        $this->flash->addMessage(
            'success_detected',
            sprintf(
                $requested
                    //TRANS: %1$s is the object name
                    ? _T('Request for %1$s has been cancelled.', 'objectslend')
                    //TRANS: %1$s is the object name
                    : _T('Reservation of %1$s has been cancelled.', 'objectslend'),
                $object->getName()
            )
        );

        return $response
            ->withStatus(301)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor('objectslend_member_borrowings', ['id' => (string)$rent->getAdherentId()])
            );
    }

    /**
     * Requests waiting for staff to accept them
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     */
    #[Route(
        name: 'objectslend_requests',
        pattern: '/requests'
    )]
    public function requests(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            $this->getTemplate('requests'),
            [
                'page_title' => _T("Requests to accept", "objectslend"),
                'requests' => (new Rents($this->zdb))->getRequests(),
                'validate_requests' => (new LendPreferences($this->preferences))
                    ->isEnabled(LendPreferences::VALIDATE_REQUESTS)
            ]
        );
        return $response;
    }

    /**
     * Accept a request, which becomes a reservation, and tell its member
     *
     * @param Response $response PSR Response
     * @param Notifier $notifier Emails to borrowers
     * @param int      $id       Request ID
     */
    #[Route(
        name: 'objectslend_request_doaccept',
        pattern: '/request/{id:\d+}/accept',
        methods: 'POST'
    )]
    public function doAccept(Response $response, Notifier $notifier, int $id): Response
    {
        $rent = new LendRent($this->zdb, $id);
        try {
            $this->getLendService()->accept($rent);
        } catch (LendException $e) {
            $this->flash->addMessage('error_detected', $e->getMessage());
            return $this->requestsResponse($response);
        }

        $this->flash->addMessage(
            'success_detected',
            sprintf(
                //TRANS: %1$s is the object name, %2$s and %3$s are dates
                _T('%1$s is reserved from %2$s to %3$s.', 'objectslend'),
                $this->getLendService()->getObject((int)$rent->getObjectId())->getName(),
                $rent->getDayBegin(),
                $rent->getDateForecast()
            )
        );
        $this->flashNotified($notifier->notify(Notifier::TEXT_RESERVED, $rent));
        return $this->requestsResponse($response);
    }

    /**
     * Decline a request, and tell its member why
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param Notifier $notifier Emails to borrowers
     * @param int      $id       Request ID
     */
    #[Route(
        name: 'objectslend_request_dodecline',
        pattern: '/request/{id:\d+}/decline',
        methods: 'POST'
    )]
    public function doDecline(Request $request, Response $response, Notifier $notifier, int $id): Response
    {
        $rent = new LendRent($this->zdb, $id);
        $reason = trim((string)($request->getParsedBody()['reason'] ?? ''));
        try {
            $this->getLendService()->decline($rent, $reason);
        } catch (LendException $e) {
            $this->flash->addMessage('error_detected', $e->getMessage());
            return $this->requestsResponse($response);
        }

        $this->flash->addMessage(
            'success_detected',
            sprintf(
                //TRANS: %1$s is the object name
                _T('Request for %1$s has been declined.', 'objectslend'),
                $this->getLendService()->getObject((int)$rent->getObjectId())->getName()
            )
        );
        $this->flashNotified($notifier->notify(Notifier::TEXT_DECLINED, $rent, reason: $reason));
        return $this->requestsResponse($response);
    }

    /**
     * Tell an email has been sent to the member
     *
     * @param bool $sent Whether it has been
     */
    private function flashNotified(bool $sent): void
    {
        if ($sent) {
            $this->flash->addMessage(
                'success_detected',
                _T("An email has been sent to the member.", "objectslend")
            );
        }
    }

    /**
     * Go back to requests
     *
     * @param Response $response PSR Response
     */
    private function requestsResponse(Response $response): Response
    {
        return $response
            ->withStatus(302)
            ->withHeader('Location', $this->routeparser->urlFor('objectslend_requests'));
    }

    /**
     * Get lend service
     */
    private function getLendService(): LendService
    {
        return new LendService(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            lendsprefs: new LendPreferences($this->preferences),
            factory: $this->factory,
            access: $this->accessControl
        );
    }
}

<?php

declare(strict_types=1);

namespace OCA\Familytable\Controller;

use OCA\Familytable\AppInfo\Application;
use OCA\Familytable\Exception\AppException;
use OCA\Familytable\Exception\ValidationException;
use OCA\Familytable\Service\FamilyService;
use OCA\Familytable\Service\PlanService;
use OCA\Familytable\Service\ShoppingService;
use OCA\Familytable\Service\WeekHelper;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Kühlschrank-Anzeige: Wochenplan, laufende Abstimmung und Einkaufsliste
 * für ein Tablet an der Wand, ohne Anmeldung, nur über einen geheimen Link.
 *
 * Wer den Link hat, kann im Namen eines Familienmitglieds abstimmen (das Kind
 * tippt auf seinen Namen). Mehr geht nicht: keine Festlegungen, keine Einstellungen.
 * Eltern erzeugen und widerrufen den Link in den Einstellungen.
 *
 * Schreibende Requests brauchen den Header „X-Familytable-Display: 1“. Ein fremder
 * Browser-Tab kann ihn ohne CORS-Freigabe nicht setzen; ein CSRF-Token taugt hier
 * nicht, weil das Tablet die Seite tagelang offen hat.
 */
class DisplayController extends Controller {
	private const THROTTLE = ['action' => 'familytable_display'];

	public function __construct(
		IRequest $request,
		private FamilyService $families,
		private PlanService $plan,
		private ShoppingService $shopping,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'familytable_display')]
	public function show(string $token): TemplateResponse {
		$family = $this->families->findByDisplayToken($token);
		if ($family === null) {
			$response = new TemplateResponse(Application::APP_ID, 'display-invalid', [], TemplateResponse::RENDER_AS_GUEST, Http::STATUS_NOT_FOUND);
			$response->throttle(self::THROTTLE);
			return $response;
		}
		Util::addScript(Application::APP_ID, 'display');
		Util::addStyle(Application::APP_ID, 'display');
		return new TemplateResponse(Application::APP_ID, 'display', ['familyName' => $family['name']], TemplateResponse::RENDER_AS_BASE);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'familytable_display')]
	public function data(string $token): JSONResponse {
		return $this->handle($token, fn (array $family) => $this->payload($family));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'familytable_display')]
	public function vote(string $token): JSONResponse {
		if ($this->request->getHeader('X-Familytable-Display') !== '1') {
			return new JSONResponse(['error' => 'Header X-Familytable-Display fehlt'], Http::STATUS_PRECONDITION_FAILED);
		}
		return $this->handle($token, function (array $family) {
			$uid = (string)$this->request->getParam('uid', '');
			$proposalId = (int)$this->request->getParam('proposalId', 0);
			if ($uid === '' || !$this->families->isMember($family, $uid)) {
				throw new ValidationException('Bitte zuerst auswählen, wer abstimmt');
			}
			$on = filter_var($this->request->getParam('vote', true), FILTER_VALIDATE_BOOLEAN);
			if ($on) {
				$this->plan->vote($family, $uid, $proposalId);
			} else {
				$this->plan->unvote($family, $uid, $proposalId);
			}
			return $this->payload($family);
		});
	}

	private function payload(array $family): array {
		$tz = $this->families->timezone($family);
		$now = $this->families->now();
		$current = $this->plan->week($family, '', null);

		// Abgestimmt wird meist schon für die nächste Woche
		$voting = null;
		[$y, $w] = WeekHelper::parseWeek(null, $tz, $now);
		for ($i = 0; $i < 3; $i++) {
			[$vy, $vw] = WeekHelper::shift($y, $w, $i, $tz);
			if ($this->families->isVotingOpen($family, $vy, $vw)) {
				$voting = $i === 0 ? $current : $this->plan->week($family, '', WeekHelper::format($vy, $vw));
				break;
			}
		}

		$items = [];
		foreach ($this->shopping->overview($family, '')['items'] as $item) {
			if ($item['status'] !== ShoppingService::STATUS_OPEN) {
				continue;
			}
			$items[] = [
				'name' => $item['name'],
				'icon' => $item['icon'],
				'category' => $item['category'],
				'amount' => $item['display']['open'],
			];
		}
		$next = $this->families->nextShopping($family);
		return [
			'family' => ['name' => $family['name'], 'meals' => $family['meals']],
			'members' => array_map(fn ($m) => ['uid' => $m['uid'], 'displayName' => $m['displayName'], 'isParent' => $m['isParent']], $this->families->members($family)),
			'now' => $this->families->iso($now, $family),
			'today' => $now->setTimezone($tz)->format('Y-m-d'),
			'week' => $current,
			'voting' => $voting,
			'shopping' => [
				'items' => $items,
				'nextShopping' => $next === null ? null : $this->families->iso($next, $family),
				'deadline' => $family['shoppingDeadline'] === null ? null : $this->families->iso($family['shoppingDeadline'], $family),
			],
			'refreshSeconds' => 60,
		];
	}

	private function handle(string $token, \Closure $fn): JSONResponse {
		$family = $this->families->findByDisplayToken($token);
		if ($family === null) {
			$response = new JSONResponse(['error' => 'Dieser Link gilt nicht mehr'], Http::STATUS_NOT_FOUND);
			$response->throttle(self::THROTTLE);
			return $response;
		}
		try {
			return new JSONResponse($fn($family));
		} catch (AppException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getStatus());
		} catch (Throwable $e) {
			$this->logger->error('Familytable display: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Interner Fehler'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

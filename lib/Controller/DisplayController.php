<?php

declare(strict_types=1);

namespace OCA\Familytable\Controller;

use OCA\Familytable\AppInfo\Application;
use OCA\Familytable\Exception\AppException;
use OCA\Familytable\Exception\ForbiddenException;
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
 * Datenschutz: optional PIN (das Tablet merkt sich danach einen Schlüssel im
 * Header „X-Familytable-Key“), „nur anzeigen“ ohne Abstimmen, Spitznamen statt
 * echter Namen. Konto-IDs verlassen den Server nie, Mitglieder heißen hier „m…“.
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
			return $this->private($response);
		}
		Util::addScript(Application::APP_ID, 'display');
		Util::addStyle(Application::APP_ID, 'display');
		// Name der Familie erst nach der PIN zeigen
		$response = new TemplateResponse(Application::APP_ID, 'display', [], TemplateResponse::RENDER_AS_BASE);
		return $this->private($response);
	}

	/** PIN prüfen; bei Erfolg den Schlüssel liefern, den sich das Tablet merkt */
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'familytable_display_pin')]
	public function unlock(string $token): JSONResponse {
		if ($this->request->getHeader('X-Familytable-Display') !== '1') {
			return new JSONResponse(['error' => 'Header X-Familytable-Display fehlt'], Http::STATUS_PRECONDITION_FAILED);
		}
		$family = $this->families->findByDisplayToken($token);
		if ($family === null) {
			$response = new JSONResponse(['error' => 'Dieser Link gilt nicht mehr'], Http::STATUS_NOT_FOUND);
			$response->throttle(self::THROTTLE);
			return $this->private($response);
		}
		if ($family['displayPin'] === null) {
			return $this->private(new JSONResponse(['key' => null]));
		}
		if (!$this->families->checkDisplayPin($family, (string)$this->request->getParam('pin', ''))) {
			$response = new JSONResponse(['error' => 'Falsche PIN'], Http::STATUS_FORBIDDEN);
			$response->throttle(['action' => 'familytable_display_pin']);
			return $this->private($response);
		}
		return $this->private(new JSONResponse(['key' => $this->families->displayKey($family)]));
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
			if ($family['displayReadonly']) {
				throw new ForbiddenException('Auf dieser Anzeige kann man nicht abstimmen');
			}
			$memberId = (string)$this->request->getParam('member', '');
			$uid = '';
			foreach ($this->families->memberUids((int)$family['id']) as $u) {
				if (hash_equals($this->memberId($family, $u), $memberId)) {
					$uid = $u;
				}
			}
			$proposalId = (int)$this->request->getParam('proposalId', 0);
			if ($uid === '') {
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
		$names = $this->names($family);
		$next = $this->families->nextShopping($family);
		return [
			'family' => ['name' => $family['name'], 'meals' => $family['meals']],
			'readonly' => $family['displayReadonly'],
			'members' => array_map(fn ($m) => [
				'id' => $this->memberId($family, $m['uid']),
				'name' => $names[$m['uid']] ?? $m['displayName'],
				'isParent' => $m['isParent'],
			], $this->families->members($family)),
			'now' => $this->families->iso($now, $family),
			'today' => $now->setTimezone($tz)->format('Y-m-d'),
			'week' => $this->cleanWeek($family, $current, $names),
			'voting' => $voting === null ? null : $this->cleanWeek($family, $voting, $names),
			'shopping' => [
				'items' => $items,
				'nextShopping' => $next === null ? null : $this->families->iso($next, $family),
				'deadline' => $family['shoppingDeadline'] === null ? null : $this->families->iso($family['shoppingDeadline'], $family),
			],
			'refreshSeconds' => 60,
		];
	}

	/** Anzeigenamen: Spitzname, sonst Vorname (erstes Wort des Anzeigenamens) */
	private function names(array $family): array {
		$nick = $this->families->nicknames((int)$family['id']);
		$out = [];
		foreach ($this->families->members($family) as $m) {
			$first = preg_split('/\s+/u', trim($m['displayName']))[0] ?? '';
			$out[$m['uid']] = $nick[$m['uid']] ?? ($first !== '' ? $first : '?');
		}
		return $out;
	}

	/** Pseudonyme Mitglieds-ID für die Anzeige (keine Konto-IDs nach außen) */
	private function memberId(array $family, string $uid): string {
		return 'm' . substr(hash_hmac('sha256', $uid, (string)$family['displayToken']), 0, 12);
	}

	/** Wochenplan nur mit dem, was die Anzeige braucht: Titel, Stimmen, Spitznamen */
	private function cleanWeek(array $family, array $plan, array $names): array {
		$days = [];
		foreach ($plan['days'] as $day) {
			$meals = [];
			foreach ($day['meals'] as $meal) {
				$meals[] = [
					'index' => $meal['index'],
					'name' => $meal['name'],
					'decision' => $meal['decision'] === null ? null : ['title' => $meal['decision']['title']],
					'proposals' => array_map(fn ($p) => [
						'id' => $p['id'],
						'title' => $p['title'],
						'votes' => $p['votes'],
						'isLeader' => $p['isLeader'],
						'voters' => array_map(fn ($v) => ['id' => $this->memberId($family, $v['uid']), 'name' => $names[$v['uid']] ?? '?'], $p['voters']),
					], $meal['proposals']),
				];
			}
			$days[] = ['date' => $day['date'], 'weekday' => $day['weekday'], 'weekdayShort' => $day['weekdayShort'], 'isToday' => $day['isToday'], 'meals' => $meals];
		}
		return [
			'week' => $plan['week'], 'weekNumber' => $plan['weekNumber'], 'start' => $plan['start'], 'end' => $plan['end'],
			'voteDeadline' => $plan['voteDeadline'], 'votingOpen' => $plan['votingOpen'], 'days' => $days,
		];
	}

	/** Nicht in Suchmaschinen, keine Weitergabe des Links als Referrer, nicht zwischenspeichern */
	private function private(Http\Response $response): Http\Response {
		$response->addHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
		$response->addHeader('Referrer-Policy', 'no-referrer');
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function handle(string $token, \Closure $fn): JSONResponse {
		$family = $this->families->findByDisplayToken($token);
		if ($family === null) {
			$response = new JSONResponse(['error' => 'Dieser Link gilt nicht mehr'], Http::STATUS_NOT_FOUND);
			$response->throttle(self::THROTTLE);
			return $response;
		}
		if ($family['displayPin'] !== null && !hash_equals($this->families->displayKey($family), $this->request->getHeader('X-Familytable-Key'))) {
			return $this->private(new JSONResponse(['error' => 'PIN nötig', 'pinRequired' => true], Http::STATUS_UNAUTHORIZED));
		}
		try {
			return $this->private(new JSONResponse($fn($family)));
		} catch (AppException $e) {
			return $this->private(new JSONResponse(['error' => $e->getMessage()], $e->getStatus()));
		} catch (Throwable $e) {
			$this->logger->error('Familytable display: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Interner Fehler'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

<?php

declare(strict_types=1);

namespace OCA\Familientisch\Controller;

use Closure;
use OCA\Familientisch\AppInfo\Application;
use OCA\Familientisch\Exception\AppException;
use OCA\Familientisch\Service\CookbookService;
use OCA\Familientisch\Service\FamilyService;
use OCA\Familientisch\Service\PlanService;
use OCA\Familientisch\Service\ShoppingService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * JSON-API unter /apps/familientisch/api/v1.
 *
 * Browser: Sitzung + CSRF-Token (Header „requesttoken“).
 * Externe Apps (iOS): Basic Auth mit App-Passwort aus Login Flow v2
 * und Header „OCS-APIREQUEST: true“ – damit greift die CSRF-Prüfung nicht.
 * Beschreibung: docs/API.md
 */
class ApiController extends Controller {
	public const API_VERSION = 1;

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private FamilyService $families,
		private PlanService $plan,
		private ShoppingService $shopping,
		private CookbookService $cookbook,
		private IAppManager $appManager,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function me(): JSONResponse {
		return $this->handle(function (string $uid) {
			$user = $this->userSession->getUser();
			return [
				'uid' => $uid,
				'displayName' => $user?->getDisplayName() ?? $uid,
				'appVersion' => $this->appManager->getAppVersion(Application::APP_ID),
				'apiVersion' => self::API_VERSION,
			];
		});
	}

	#[NoAdminRequired]
	public function groups(): JSONResponse {
		return $this->handle(fn (string $uid) => $this->families->availableGroups($uid));
	}

	#[NoAdminRequired]
	public function families(): JSONResponse {
		return $this->handle(function (string $uid) {
			return array_map(function ($f) use ($uid) {
				$out = $this->families->serialize($f, $uid);
				$out['counts'] = $this->shopping->counts($f);
				return $out;
			}, $this->families->listForUser($uid));
		});
	}

	#[NoAdminRequired]
	public function createFamily(): JSONResponse {
		return $this->handle(function (string $uid) {
			$f = $this->families->create($uid, (string)$this->param('groupId', ''), $this->param('name'));
			return $this->familyDetail($f, $uid);
		}, Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function family(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail($this->families->requireMember($familyId, $uid), $uid));
	}

	#[NoAdminRequired]
	public function updateFamily(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail(
			$this->families->update($familyId, $uid, $this->body(['name', 'meals', 'voteWeekday', 'voteTime', 'timezone'])), $uid));
	}

	#[NoAdminRequired]
	public function deleteFamily(int $familyId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId) {
			$this->families->delete($familyId, $uid);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function setParents(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail(
			$this->families->setParents($familyId, $uid, (array)$this->param('parents', [])), $uid));
	}

	#[NoAdminRequired]
	public function plan(int $familyId, ?string $week = null): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->week($this->families->requireMember($familyId, $uid), $uid, $week));
	}

	#[NoAdminRequired]
	public function propose(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->propose(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['date', 'day', 'meal', 'title', 'recipeId'])), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function deleteProposal(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $proposalId) {
			$this->plan->deleteProposal($this->families->requireMember($familyId, $uid), $uid, $proposalId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function vote(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->vote($this->families->requireMember($familyId, $uid), $uid, $proposalId));
	}

	#[NoAdminRequired]
	public function unvote(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->unvote($this->families->requireMember($familyId, $uid), $uid, $proposalId));
	}

	#[NoAdminRequired]
	public function decide(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->decide(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['proposalId', 'date', 'day', 'meal', 'title', 'recipeId'])));
	}

	#[NoAdminRequired]
	public function undecide(int $familyId, string $date, int $meal): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $date, $meal) {
			$this->plan->undecide($this->families->requireMember($familyId, $uid), $uid, $date, $meal);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function shopping(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->overview($this->families->requireMember($familyId, $uid), $uid));
	}

	#[NoAdminRequired]
	public function addItem(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->add(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['name', 'quantity', 'unit', 'haveQuantity', 'note', 'parse', 'clientId'])), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	public function updateItem(int $familyId, int $itemId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->update(
			$this->families->requireMember($familyId, $uid), $uid, $itemId, $this->body(['name', 'quantity', 'unit', 'haveQuantity', 'note', 'done'])));
	}

	#[NoAdminRequired]
	public function deleteItem(int $familyId, int $itemId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $itemId) {
			$this->shopping->delete($this->families->requireMember($familyId, $uid), $uid, $itemId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function clearDone(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => ['deleted' => $this->shopping->clearDone($this->families->requireMember($familyId, $uid))]);
	}

	#[NoAdminRequired]
	public function acceptSuggestion(int $familyId, int $itemId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->accept(
			$this->families->requireMember($familyId, $uid), $uid, $itemId, $this->param('haveQuantity')));
	}

	#[NoAdminRequired]
	public function dismissSuggestion(int $familyId, int $itemId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $itemId) {
			$this->shopping->dismiss($this->families->requireMember($familyId, $uid), $itemId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	public function acceptAllSuggestions(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => ['accepted' => $this->shopping->acceptAll($this->families->requireMember($familyId, $uid))]);
	}

	#[NoAdminRequired]
	public function setShoppingDeadline(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->setDeadline(
			$this->families->requireMember($familyId, $uid), $uid, $this->param('deadline')));
	}

	#[NoAdminRequired]
	public function cookbookSearch(int $familyId, string $q = '', int $limit = 20): JSONResponse {
		return $this->handle(fn (string $uid) => $this->cookbook->search($this->families->requireMember($familyId, $uid), $q, $limit));
	}

	#[NoAdminRequired]
	public function cookbookRecipe(int $familyId, string $recipeId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $recipeId) {
			$recipe = $this->cookbook->recipe($this->families->requireMember($familyId, $uid), $recipeId);
			if ($recipe === null) {
				throw new \OCA\Familientisch\Exception\NotFoundException('Rezept nicht gefunden');
			}
			return $recipe;
		});
	}

	#[NoAdminRequired]
	public function setCookbook(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->cookbook->configure($familyId, $uid, $this->body(['use', 'folder'])));
	}

	private function familyDetail(array $family, string $uid): array {
		$out = $this->families->serialize($family, $uid, true);
		$out['cookbook'] = $this->cookbook->status($family, $uid);
		$out['counts'] = $this->shopping->counts($family);
		return $out;
	}

	/** Nur die erlaubten Felder aus dem JSON-Body übernehmen (fehlende bleiben weg) */
	private function body(array $keys): array {
		$params = $this->request->getParams();
		$out = [];
		foreach ($keys as $k) {
			if (array_key_exists($k, $params)) {
				$out[$k] = $params[$k];
			}
		}
		return $out;
	}

	private function param(string $key, mixed $default = null): mixed {
		return $this->request->getParam($key, $default);
	}

	private function handle(Closure $fn, int $status = Http::STATUS_OK): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'Nicht angemeldet'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new JSONResponse($fn($user->getUID()), $status);
		} catch (AppException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getStatus());
		} catch (Throwable $e) {
			$this->logger->error('Familientisch: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => 'Interner Fehler'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

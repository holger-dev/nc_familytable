<?php

declare(strict_types=1);

namespace OCA\Familytable\Controller;

use Closure;
use OCA\Familytable\AppInfo\Application;
use OCA\Familytable\Exception\AppException;
use OCA\Familytable\Service\CookbookService;
use OCA\Familytable\Service\FamilyService;
use OCA\Familytable\Service\GroceriesService;
use OCA\Familytable\Service\ListService;
use OCA\Familytable\Service\PlanService;
use OCA\Familytable\Service\ShoppingService;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * JSON-API unter /apps/familytable/api/v1.
 *
 * Browser: Sitzung + CSRF-Token (Header „requesttoken“).
 * Externe Apps (iOS): Basic Auth mit App-Passwort aus Login Flow v2
 * und Header „OCS-APIREQUEST: true“.
 *
 * Die CSRF-Prüfung macht der Controller selbst (siehe checkCsrf), weil
 * Nextcloud 29/30 den Header OCS-APIREQUEST nur bei OCS-Controllern als
 * Ersatz für das CSRF-Token akzeptiert.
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
		private ListService $lists,
		private GroceriesService $groceries,
		private IAppManager $appManager,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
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
	#[NoCSRFRequired]
	public function groups(): JSONResponse {
		return $this->handle(fn (string $uid) => $this->families->availableGroups($uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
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
	#[NoCSRFRequired]
	public function createFamily(): JSONResponse {
		return $this->handle(function (string $uid) {
			$groupId = $this->param('groupId');
			$f = $this->families->create($uid, $groupId === null ? null : (string)$groupId, $this->param('name'));
			return $this->familyDetail($f, $uid);
		}, Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function family(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail($this->families->requireMember($familyId, $uid), $uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateFamily(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail(
			$this->families->update($familyId, $uid, $this->body(['name', 'meals', 'voteWeekday', 'voteTime', 'timezone', 'shoppingWeekday', 'shoppingTime'])), $uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteFamily(int $familyId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId) {
			$this->families->delete($familyId, $uid);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setParents(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail(
			$this->families->setParents($familyId, $uid, (array)$this->param('parents', [])), $uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function addMember(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail($this->families->addMember(
			$familyId, $uid, (string)$this->param('uid', ''), filter_var($this->param('isParent', false), FILTER_VALIDATE_BOOLEAN)), $uid), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function removeMember(int $familyId, string $memberUid): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $memberUid) {
			$family = $this->families->removeMember($familyId, $uid, $memberUid);
			// Wer sich selbst entfernt, sieht die Familie danach nicht mehr
			return $memberUid === $uid ? ['left' => true] : $this->familyDetail($family, $uid);
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function importGroupMembers(int $familyId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId) {
			$r = $this->families->importGroup($familyId, $uid, $this->param('groupId'));
			return ['added' => $r['added'], 'family' => $this->familyDetail($r['family'], $uid)];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function searchUsers(int $familyId, string $q = '', int $limit = 20): JSONResponse {
		return $this->handle(fn (string $uid) => $this->families->searchUsers($this->families->requireParent($familyId, $uid), $q, $limit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function plan(int $familyId, ?string $week = null): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->week($this->families->requireMember($familyId, $uid), $uid, $week));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function propose(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->propose(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['date', 'day', 'meal', 'title', 'recipeId'])), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteProposal(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $proposalId) {
			$this->plan->deleteProposal($this->families->requireMember($familyId, $uid), $uid, $proposalId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function vote(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->vote($this->families->requireMember($familyId, $uid), $uid, $proposalId, $this->forUid()));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function unvote(int $familyId, int $proposalId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->unvote($this->families->requireMember($familyId, $uid), $uid, $proposalId, $this->forUid()));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function decide(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->decide(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['proposalId', 'date', 'day', 'meal', 'title', 'recipeId', 'add'])));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function undecide(int $familyId, string $date, int $meal): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $date, $meal) {
			$this->plan->undecide($this->families->requireMember($familyId, $uid), $uid, $date, $meal);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function undecideOne(int $familyId, int $decisionId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $decisionId) {
			$this->plan->undecideOne($this->families->requireMember($familyId, $uid), $uid, $decisionId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function decideLeaders(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->plan->decideLeaders(
			$this->families->requireMember($familyId, $uid), $uid, $this->param('week')));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function syncShopping(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->sync(
			$this->families->requireMember($familyId, $uid), $uid, $this->param('week')));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateMember(int $familyId, string $memberUid): JSONResponse {
		return $this->handle(fn (string $uid) => $this->familyDetail(
			$this->families->setNickname($familyId, $uid, $memberUid, $this->param('nickname')), $uid));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shopping(int $familyId): JSONResponse {
		$list = $this->param('list');
		return $this->handle(fn (string $uid) => $this->shopping->overview($this->families->requireMember($familyId, $uid), $uid,
			$list === null || $list === '' ? null : (int)$list));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function addItem(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->add(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['name', 'quantity', 'unit', 'haveQuantity', 'note', 'parse', 'clientId', 'merge', 'listId'])), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateItem(int $familyId, int $itemId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->update(
			$this->families->requireMember($familyId, $uid), $uid, $itemId, $this->body(['name', 'quantity', 'unit', 'haveQuantity', 'note', 'done', 'listId'])));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteItem(int $familyId, int $itemId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $itemId) {
			$this->shopping->delete($this->families->requireMember($familyId, $uid), $uid, $itemId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function clearDone(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => ['deleted' => $this->shopping->clearDone($this->families->requireMember($familyId, $uid))]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function acceptSuggestion(int $familyId, int $itemId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->accept(
			$this->families->requireMember($familyId, $uid), $uid, $itemId, $this->param('haveQuantity'), $this->param('listId')));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dismissSuggestion(int $familyId, int $itemId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $itemId) {
			$this->shopping->dismiss($this->families->requireMember($familyId, $uid), $itemId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function acceptAllSuggestions(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => ['accepted' => $this->shopping->acceptAll($this->families->requireMember($familyId, $uid), $uid, $this->param('listId'))]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shoppingLists(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->lists->all($this->families->requireMember($familyId, $uid)));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function createShoppingList(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->lists->create(
			$this->families->requireMember($familyId, $uid), $uid, $this->body(['name', 'icon', 'categories', 'groceriesListId'])), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateShoppingList(int $familyId, int $listId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->lists->update(
			$this->families->requireMember($familyId, $uid), $uid, $listId, $this->body(['name', 'icon', 'categories', 'position', 'groceriesListId'])));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteShoppingList(int $familyId, int $listId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $listId) {
			$this->lists->delete($this->families->requireMember($familyId, $uid), $uid, $listId);
			return ['deleted' => true];
		});
	}

	/** Groceries-Listen, in die die Person schreiben darf (leer, wenn Groceries fehlt) */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function groceriesLists(int $familyId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId) {
			$this->families->requireMember($familyId, $uid);
			return ['available' => $this->groceries->available($uid), 'lists' => $this->groceries->lists($uid)];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function setShoppingDeadline(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->setDeadline(
			$this->families->requireMember($familyId, $uid), $uid, $this->param('deadline')));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function catalog(): JSONResponse {
		return $this->handle(fn (string $uid) => [
			'version' => \OCA\Familytable\Service\Catalog::VERSION,
			'language' => \OCA\Familytable\Service\Catalog::language($this->l->getLanguageCode()),
			'categories' => array_map(fn (array $c) => ['name' => $this->l->t($c['name'])] + $c, \OCA\Familytable\Service\Catalog::categories()),
			'items' => array_map(function ($i) {
				unset($i['rank']);
				return $i;
			}, \OCA\Familytable\Service\Catalog::all(\OCA\Familytable\Service\Catalog::language($this->l->getLanguageCode()))),
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shoppingSuggest(int $familyId, string $q = '', int $limit = 24): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->suggest($this->families->requireMember($familyId, $uid), $q, $limit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function shoppingUsage(int $familyId, int $limit = 500): JSONResponse {
		return $this->handle(fn (string $uid) => $this->shopping->usage($this->families->requireMember($familyId, $uid), $limit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function forgetHistory(int $familyId): JSONResponse {
		return $this->handle(fn (string $uid) => ['forgotten' => $this->shopping->forget(
			$this->families->requireMember($familyId, $uid), (string)$this->param('name', ''))]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function cookbookSearch(int $familyId, string $q = '', int $limit = 20): JSONResponse {
		return $this->handle(fn (string $uid) => $this->cookbook->search($this->families->requireMember($familyId, $uid), $q, $limit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function cookbookRecipe(int $familyId, string $recipeId): JSONResponse {
		return $this->handle(function (string $uid) use ($familyId, $recipeId) {
			$recipe = $this->cookbook->recipe($this->families->requireMember($familyId, $uid), $recipeId);
			if ($recipe === null) {
				throw new \OCA\Familytable\Exception\NotFoundException($this->l->t('Rezept nicht gefunden'));
			}
			return $recipe;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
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

	/** Optional: im Namen eines Mitglieds abstimmen (nur Eltern), Body {"uid": "lena"} */
	private function forUid(): ?string {
		$v = $this->param('uid');
		return is_string($v) && $v !== '' ? $v : null;
	}

	private function param(string $key, mixed $default = null): mixed {
		return $this->request->getParam($key, $default);
	}

	/**
	 * Schreibende Requests brauchen entweder ein gültiges CSRF-Token (Browser)
	 * oder den Header „OCS-APIREQUEST: true“. Ein fremder Browser-Tab kann
	 * diesen Header nicht ohne CORS-Freigabe setzen, die es hier nicht gibt.
	 */
	private function checkCsrf(): bool {
		if (in_array($this->request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
			return true;
		}
		if (strtolower($this->request->getHeader('OCS-APIREQUEST')) === 'true') {
			return true;
		}
		return $this->request->passesCSRFCheck();
	}

	private function handle(Closure $fn, int $status = Http::STATUS_OK): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Nicht angemeldet')], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->checkCsrf()) {
			return new JSONResponse(['error' => $this->l->t('CSRF-Prüfung fehlgeschlagen. Externe Apps müssen den Header „OCS-APIREQUEST: true“ senden.')], Http::STATUS_PRECONDITION_FAILED);
		}
		try {
			return new JSONResponse($fn($user->getUID()), $status);
		} catch (AppException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getStatus());
		} catch (Throwable $e) {
			$this->logger->error('Familytable: ' . $e->getMessage(), ['exception' => $e]);
			return new JSONResponse(['error' => $this->l->t('Interner Fehler')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}

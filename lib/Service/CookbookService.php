<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Liest Rezepte direkt aus dem Rezeptordner der App „Kochbuch“ (Cookbook):
 * ein Unterordner pro Rezept mit einer recipe.json (schema.org/Recipe).
 * Funktioniert auch, wenn Cookbook selbst gerade deaktiviert ist.
 */
class CookbookService {

	public function __construct(
		private IRootFolder $rootFolder,
		private IConfig $config,
		private IAppManager $appManager,
		private IURLGenerator $urlGenerator,
		private FamilyService $families,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
	}

	/** Pfad des Rezeptordners (relativ zum Dateien-Ordner der Kochbuch-Person) */
	public function folderPath(array $family): string {
		if ($family['cookbookFolder'] !== null) {
			return $family['cookbookFolder'];
		}
		$path = $this->config->getUserValue($family['cookbookUid'], 'cookbook', 'folder', '');
		return $path !== '' ? $path : '/Rezepte';
	}

	public function folder(array $family): ?Folder {
		try {
			$userFolder = $this->rootFolder->getUserFolder($family['cookbookUid']);
		} catch (Throwable $e) {
			return null;
		}
		$candidates = [$this->folderPath($family)];
		if ($family['cookbookFolder'] === null && $this->config->getUserValue($family['cookbookUid'], 'cookbook', 'folder', '') === '') {
			$candidates[] = '/Recipes';
		}
		foreach ($candidates as $path) {
			try {
				$node = $userFolder->get($path);
				if ($node instanceof Folder) {
					return $node;
				}
			} catch (Throwable) {
			}
		}
		return null;
	}

	public function status(array $family, string $uid): array {
		$isMine = $family['cookbookUid'] === $uid;
		$folder = $this->folder($family);
		return [
			'ownerUid' => $family['cookbookUid'],
			'ownerDisplayName' => $this->families->displayName($family['cookbookUid']),
			'isMine' => $isMine,
			// Den Pfad sieht nur, wessen Kochbuch es ist.
			'folder' => $isMine ? $this->folderPath($family) : null,
			'customFolder' => $isMine && $family['cookbookFolder'] !== null,
			'available' => $folder !== null,
			'cookbookAppEnabled' => $this->appManager->isEnabledForUser('cookbook'),
		];
	}

	/** Rezepte suchen (Name des Rezeptordners bzw. recipe.json) */
	public function search(array $family, string $query, int $limit = 20): array {
		$folder = $this->folder($family);
		if ($folder === null) {
			return [];
		}
		$words = array_filter(preg_split('/\s+/u', mb_strtolower(trim($query))) ?: []);
		$hits = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if (!$node instanceof Folder) {
				continue;
			}
			$name = $node->getName();
			$hay = mb_strtolower($name);
			$ok = true;
			foreach ($words as $w) {
				if (!str_contains($hay, $w)) {
					$ok = false;
					break;
				}
			}
			if (!$ok || !$node->nodeExists('recipe.json')) {
				continue;
			}
			$score = $words === [] ? 0 : (str_starts_with($hay, reset($words)) ? 0 : 1);
			$hits[] = ['id' => (string)$node->getId(), 'name' => $name, 'url' => $this->recipeUrl((string)$node->getId()), '_s' => $score];
		}
		usort($hits, fn ($a, $b) => ($a['_s'] <=> $b['_s']) ?: strcasecmp($a['name'], $b['name']));
		$hits = array_slice($hits, 0, max(1, min(100, $limit)));
		return array_map(function ($h) {
			unset($h['_s']);
			return $h;
		}, $hits);
	}

	/** Rezept mit Zutaten laden; null, wenn es (nicht mehr) im Rezeptordner liegt */
	public function recipe(array $family, string $recipeId): ?array {
		if (!ctype_digit($recipeId)) {
			return null;
		}
		$folder = $this->folder($family);
		if ($folder === null) {
			return null;
		}
		$nodes = $folder->getById((int)$recipeId);
		foreach ($nodes as $node) {
			if (!$node instanceof Folder || $node->getParent()->getId() !== $folder->getId()) {
				continue;
			}
			try {
				$file = $node->get('recipe.json');
				if (!$file instanceof File) {
					continue;
				}
				$data = json_decode($file->getContent(), true);
			} catch (Throwable $e) {
				$this->logger->info('Familytable: Rezept nicht lesbar', ['exception' => $e]);
				continue;
			}
			if (!is_array($data)) {
				continue;
			}
			$ingredients = [];
			foreach ((array)($data['recipeIngredient'] ?? []) as $line) {
				if (is_string($line) && trim($line) !== '') {
					$ingredients[] = trim($line);
				}
			}
			$yield = $data['recipeYield'] ?? null;
			return [
				'id' => (string)$node->getId(),
				'name' => is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : $node->getName(),
				'ingredients' => $ingredients,
				'yield' => is_numeric($yield) ? (int)$yield : null,
				'url' => $this->recipeUrl((string)$node->getId()),
			];
		}
		return null;
	}

	public function recipeUrl(string $recipeId): string {
		return $this->urlGenerator->getAbsoluteURL('/index.php/apps/cookbook/#/recipe/' . rawurlencode($recipeId));
	}

	/**
	 * Kochbuch ändern: {use: "mine"} übernimmt das eigene Kochbuch (nur Eltern),
	 * {folder: "/Pfad"|null} ändert den Ordner (nur die Person, deren Kochbuch es ist).
	 */
	public function configure(int $familyId, string $uid, array $data): array {
		$family = $this->families->requireParent($familyId, $uid);
		if (($data['use'] ?? null) === 'mine') {
			$this->families->setCookbook($familyId, $uid, null);
			$family = $this->families->find($familyId);
		}
		if (array_key_exists('folder', $data)) {
			if ($family['cookbookUid'] !== $uid) {
				throw new ForbiddenException($this->l->t('Den Ordner kann nur die Person ändern, deren Kochbuch verwendet wird'));
			}
			$folder = $data['folder'];
			if ($folder === null || trim((string)$folder) === '') {
				$folder = null;
			} else {
				$folder = '/' . trim(str_replace('\\', '/', (string)$folder), '/');
				if (str_contains($folder, '/../') || str_ends_with($folder, '/..')) {
					throw new ValidationException($this->l->t('Ungültiger Ordner'));
				}
				try {
					$node = $this->rootFolder->getUserFolder($uid)->get($folder);
				} catch (Throwable) {
					throw new NotFoundException($this->l->t('Ordner nicht gefunden'));
				}
				if (!$node instanceof Folder) {
					throw new ValidationException($this->l->t('Das ist kein Ordner'));
				}
			}
			$this->families->setCookbook($familyId, $uid, $folder);
			$family = $this->families->find($familyId);
		}
		return $this->status($family, $uid);
	}
}

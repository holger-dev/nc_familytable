<?php

declare(strict_types=1);

namespace OCA\Familytable\Exception;

use Exception;

/** Fachlicher Fehler mit übersetzter Meldung (Quelltext deutsch) für die Oberfläche */
abstract class AppException extends Exception {
	abstract public function getStatus(): int;
}

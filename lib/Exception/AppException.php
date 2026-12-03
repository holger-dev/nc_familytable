<?php

declare(strict_types=1);

namespace OCA\Familientisch\Exception;

use Exception;

/** Fachlicher Fehler mit deutscher Meldung für die Oberfläche */
abstract class AppException extends Exception {
	abstract public function getStatus(): int;
}

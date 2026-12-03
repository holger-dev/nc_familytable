<?php

declare(strict_types=1);

namespace OCA\Familytable\Exception;

class ValidationException extends AppException {
	public function getStatus(): int {
		return 400;
	}
}

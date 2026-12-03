<?php

declare(strict_types=1);

namespace OCA\Familientisch\Exception;

class ConflictException extends AppException {
	public function getStatus(): int {
		return 409;
	}
}

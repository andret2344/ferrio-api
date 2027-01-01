<?php

namespace App\Entity;

enum ReportType: string
{
	case WRONG_DATE = 'WRONG_DATE';
	case WRONG_NAME = 'WRONG_NAME';
	case WRONG_COUNTRY = 'WRONG_COUNTRY';
	case WRONG_DESCRIPTION = 'WRONG_DESCRIPTION';
	case NOT_EXISTS = 'NOT_EXISTS';
	case DUPLICATE = 'DUPLICATE';
	case OTHER = 'OTHER';

	/**
	 * @return string[]
	 */
	public static function values(): array
	{
		return array_column(self::cases(), 'value');
	}
}

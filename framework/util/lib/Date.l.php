<?php
namespace util;


/**
 * Translated dates handling
 */
class DateLib {

	const DATE = 'date';

	/**
	 * Compare two dates
	 *
	 * @param mixed $date1
	 * @param mixed $date2
	 * @return int 0 if the dates are equal, < 0 if $date1 is the smallest or > 0 if $date1 is the biggest
	 */
	public static function compare($date1, $date2): int {

		if(is_int($date1)) {
			$compare1 = date('Y-m-d H:i:s', $date1);
		} else {
			$date = new \DateTime($date1);
			$compare1 = $date->format('Y-m-d H:i:s');
		}

		if(is_int($date2)) {
			$compare2 = date('Y-m-d H:i:s', $date2);
		} else {
			$date = new \DateTime($date2);
			$compare2 = $date->format('Y-m-d H:i:s');
		}

		return strcmp($compare1, $compare2);

	}

	/**
	 * Get a timestamp from a YYYY-MM-DD HH:MM:SS
	 *
	 * @param string $date The date
	 */
	public static function timestamp(string $date): string {

		if(ctype_digit($date)) {
			return (int)$date;
		}

		if(strlen($date) === 10) {
			$date .= ' 00:00:00';
		}

		return mktime(
			(int)substr($date, 11, 2),
			(int)substr($date, 14, 2),
			(int)substr($date, 17, 2),
			(int)substr($date, 5, 2),
			(int)substr($date, 8, 2),
			(int)substr($date, 0, 4)
		);

	}

	/**
	 * Une date du calendrier, écrite AAAA-MM-JJ et sans rien autour : c'est la date qu'accepte une colonne `date`
	 */
	public static function isValid(string $date): bool {
		return \Filter::check('date', $date);
	}

	/**
	 * Return interval timestamp between two date
	 * @param string $maxDate date/datetime/time
	 * @param string $minDate date/datetime/time
	 */
	public static function interval(string $maxDate, string $minDate): string {

		$maxDate = self::timestamp($maxDate);
		$minDate = self::timestamp($minDate);

		return ($maxDate - $minDate);

	}

	/**
	 * Convert weeks to months
	 */
	public static function convertWeeksToMonths(array $weeks, bool $mostDays = TRUE) {

		$months = [];

		foreach($weeks as $week) {

			$firstDate = strtotime($week);

			if($mostDays === FALSE or date('t', $firstDate) - date('d', $firstDate) >= 3) {
				$months[] = date('Y-m', $firstDate);
			}

			$lastDate = strtotime($week.' + 6 DAY');

			if($mostDays === FALSE or (int)date('d', $lastDate) > 3) {
				$months[] = date('Y-m', $lastDate);
			}

		}

		$months = array_unique($months);
		$months = array_merge($months);

		return $months;

	}

	/**
	 * Convert months to weeks
	 */
	public static function convertMonthsToWeeks(array $months, bool $mostDays = TRUE) {

		$weeks = [];

		foreach($months as $month) {

			$firstDay = (int)date('d', strtotime('first monday of '.$month));
			$firstWeek = $month.'-'.sprintf('%02d', $firstDay);
			$firstMonday = strtotime($firstWeek);

			if($mostDays) {
				if($firstDay > 4) {
					$firstMonday = strtotime($firstWeek.' - 1 week');
				}
			} else {
				if($firstDay !== 1) {
					$firstMonday = strtotime($firstWeek.' - 1 week');
				}
			}

			if($mostDays) {
				$lastDate = strtotime(date('Y-m-d', strtotime('last day of '.$month)).' - 3 days');
			} else {
				$lastDate = strtotime(date('Y-m-d', strtotime('last day of '.$month)));
			}

			for($monday = $firstMonday; $monday <= $lastDate; $monday = strtotime(date('Y-m-d', $monday).' + 1 week')) {
				$weeks[] = date('o-\WW', $monday);
			}

		}

		$weeks = array_unique($weeks);
		$weeks = array_merge($weeks);

		return $weeks;

	}

	/**
	 * return age at today date
	 * if $dateRef != null compute age at $dateRef date
	 * @return int
	 */
	public static function getAge(string $date, ?string $dateRef = NULL): int {

		$month = (int)substr($date, 5, 2);
		$day = (int)substr($date, 8, 2);
		$year = (int)substr($date, 0, 4);

		if($dateRef === NULL) {
			$d = (int)\Clock::format('d') - $day;
			$m = (int)\Clock::format('m') - $month;
			$y = \Clock::year() - $year;
		} else {
			$d = (int)substr($dateRef, 8, 2) - $day;
			$m = (int)substr($dateRef, 5, 2) - $month;
			$y = (int)substr($dateRef, 0, 4) - $year;
		}
		return $y + max(-1, min(0, $m * 40 + $d));
	}

}
?>

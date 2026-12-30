<?php
namespace api;

/**
 * Deux compteurs suivent le même chemin, chacun dans sa table. Une clé compte les appels de sa structure
 * (`RateLimit.reference`). Un jeton officiel compte ceux de sa personne (`RateLimitUser.user`) : il la sert dans
 * toutes ses structures, et ses appels n'entament pas le quota de la structure qu'ils nomment. La
 * ligne neuve porte la clé du compteur, que `$property` nomme.
 */
class RateLimitLib extends RateLimitCrud {

	const WINDOW_LOG = 86400;

	public static function getLimitsReached(int $reference): array {
		return self::getCounts(new RateLimit(['reference' => $reference]), 'reference');
	}

	public static function validateAccessToken(AccessToken $eAccessToken): void {

		if($eAccessToken->isOfficial()) {
			self::validate(new RateLimitUser(['user' => $eAccessToken['user']]), 'user', ...self::getLimits($eAccessToken));
		} else {
			self::validate(new RateLimit(['reference' => $eAccessToken['reference']]), 'reference', ...self::getLimits($eAccessToken));
		}

	}

	/**
	 * Un refus de quota a sa ligne au journal jusqu'à `ApiSetting::RATE_LIMIT_LOG_DAY` par jour. Il se compte par
	 * structure pour une clé et par personne pour un jeton officiel, comme le quota, mais dans Redis : `RateLimit` et
	 * `RateLimitUser` ne comptent que les appels acceptés.
	 */
	public static function acceptLog(AccessToken $eAccessToken): bool {
		return self::incrementLog('api-rate-limit-log', $eAccessToken);
	}

	/**
	 * Le refus d'un jeton qui n'ouvre plus l'API (`AccessToken::acceptApi()`) a sa ligne au journal jusqu'au même nombre
	 * par jour, dans un compte à part : répété, il n'y prend pas la place des refus d'une clé valable.
	 */
	public static function acceptLogDead(AccessToken $eAccessToken): bool {
		return self::incrementLog('api-dead-log', $eAccessToken);
	}

	private static function incrementLog(string $scope, AccessToken $eAccessToken): bool {

		$counter = $eAccessToken->isOfficial() ? 'user-'.$eAccessToken['user']['id'] : 'reference-'.$eAccessToken['reference'];

		return (\user\ThrottleLib::increment($scope, $counter.'-'.\Clock::date(), self::WINDOW_LOG) <= ApiSetting::RATE_LIMIT_LOG_DAY);

	}

	/**
	 * Les plafonds par seconde, par minute et par jour du compteur du jeton, hors de `validate()` : celle-ci ne
	 * compte rien en dev, et un test éprouve ainsi ceux que l'installation applique.
	 *
	 * @return int[]
	 */
	private static function getLimits(AccessToken $eAccessToken): array {

		if($eAccessToken->isOfficial()) {
			return [ApiSetting::RATE_LIMIT_USER_SECOND, ApiSetting::RATE_LIMIT_USER_MINUTE, ApiSetting::RATE_LIMIT_USER_DAY];
		} else {
			return [ApiSetting::RATE_LIMIT_SECOND, ApiSetting::getMinuteLimit(), ApiSetting::getDayLimit($eAccessToken['reference'])];
		}

	}

	private static function validate(RateLimit|RateLimitUser $eRateLimit, string $property, int $limitSecond, int $limitMinute, int $limitDay): void {

		if(ApiSetting::$rateLimitActive === FALSE) {
			return;
		}

		$eRateLimit['timestamp'] = $eRateLimit::model()->now('timestamp');

		self::validateCounts($eRateLimit, $property, $limitMinute, $limitDay);

		try {

			$eRateLimit::model()->insert($eRateLimit);

		} catch(\DuplicateException) {

			if(
				$eRateLimit::model()
					->where($property, $eRateLimit[$property])
					->whereTimestamp($eRateLimit['timestamp'])
					->whereCalls('<', $limitSecond)
					->update([
						'calls' => new \Sql('calls + 1')
					]) === 0
			) {
				throw new \RateLimitApiException('Rate limit exceeded (max '.$limitSecond.' par second)', 'rate_limit_second', ['limit' => $limitSecond]);
			}

		}

	}

	public static function validateReached(int $reference): void {
		self::validateCounts(new RateLimit(['reference' => $reference]), 'reference', ApiSetting::getMinuteLimit(), ApiSetting::getDayLimit($reference));
	}

	private static function validateCounts(RateLimit|RateLimitUser $eRateLimit, string $property, int $limitMinute, int $limitDay): void {

		$limitsReached = self::getCounts($eRateLimit, $property);

		if($limitsReached['minute'] >= $limitMinute) {
			throw new \RateLimitApiException('Rate limit exceeded (max '.$limitMinute.' par minute)', 'rate_limit_minute', ['limit' => $limitMinute], 60);
		}

		if($limitsReached['day'] >= $limitDay) {
			throw new \RateLimitApiException('Rate limit exceeded (max '.$limitDay.' par day, reset at midnight)', 'rate_limit_day', ['limit' => $limitDay], strtotime('tomorrow', \Clock::timestamp()) - \Clock::timestamp());
		}

	}

	private static function getCounts(RateLimit|RateLimitUser $eRateLimit, string $property): array {

		return $eRateLimit::model()
			->select([
				'day' => new \Sql('SUM(IF(timestamp >= UNIX_TIMESTAMP(CURRENT_DATE), calls, 0))', 'int'),
				'minute' => new \Sql('SUM(IF(timestamp > UNIX_TIMESTAMP(NOW()) - 60, calls, 0))', 'int'),
			])
			->where($property, $eRateLimit[$property])
			->whereTimestamp('>', new \Sql('LEAST(UNIX_TIMESTAMP(CURRENT_DATE) - 1, UNIX_TIMESTAMP(NOW()) - 60)'))
			->get()
			->getArrayCopy();

	}

	public static function clean(): void {

		RateLimit::model()
			->where('timestamp < UNIX_TIMESTAMP(NOW() - INTERVAL 14 DAY)')
			->delete();

		RateLimitUser::model()
			->where('timestamp < UNIX_TIMESTAMP(NOW() - INTERVAL 14 DAY)')
			->delete();

	}

}
?>

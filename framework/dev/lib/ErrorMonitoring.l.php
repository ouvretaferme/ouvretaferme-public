<?php
namespace dev;

/**
 * Monitor errors
 */
class ErrorMonitoringLib {

	public static function export(): \Collection {

		$cError = Error::model()
			->select(Error::model()->getProperties())
			->whereExported(FALSE)
			->sort('createdAt')
			->getCollection(0, 1000);

		if($cError->notEmpty()) {

			Error::model()
				->whereId('IN', $cError)
				->update([
					'exported' => TRUE
				]);

		}

		foreach($cError as $key => $eError) {
			unset($cError[$key]['id']);
		}

		return $cError;

	}

	/**
	 * Close an error
	 */
	public static function close(Error $eError) {

		$eError->merge([
			'status' => Error::CLOSE,
			'statusUpdatedAt' => new \Sql('NOW()')
		]);

		Error::model()
			->select('status', 'statusUpdatedAt')
			->update($eError);

	}

	/**
	 * Close errors
	 */
	public static function closeByMessage($message): int {

		return Error::model()
			->whereMessage('LIKE', '%'.$message.'%')
			->update([
				'status' => Error::CLOSE,
				'statusUpdatedAt' => new \Sql('NOW()')
			]);

	}

	/**
	 * Get an error by ID
	 */
	public static function getById(mixed $id): \Element {

		return Error::model()
			->select(Error::getSelection())
			->whereId($id)
			->get();

	}

	/**
	 * Les erreurs ouvertes puis les validées des trente derniers jours, les plus récentes d'abord dans chaque état, et leur
	 * nombre sur toutes les pages.
	 */
	public static function getLast(int $offset, int $limit, \Search $search): array {

		self::applySearch($search);

		$cError = Error::model()
			->select(Error::getSelection())
			->option('count')
			->sort([
				'status' => SORT_ASC,
				'id' => SORT_DESC
			])
			->getCollection($offset, $limit, 'id');

		return [$cError, Error::model()->found()];

	}

	/**
	 * Le nombre d'erreurs de chaque jour affiché par la page, par état. La page peut commencer ou finir au milieu d'un
	 * jour : le compte le prend en entier, sous la recherche de la liste.
	 *
	 * @return array<string, array<string, int>> [état => [AAAA-MM-JJ => nombre]]
	 */
	public static function countByDay(\Collection $cError, \Search $search): array {

		$dates = [];

		foreach($cError as $eError) {
			$dates[$eError['status']][] = substr($eError['createdAt'], 0, 10);
		}

		$days = [];

		foreach($dates as $status => $statusDates) {

			self::applySearch($search);

			$days[$status] = Error::model()
				->select([
					'day' => new \Sql('DATE(createdAt)'),
					'count' => new \Sql('COUNT(*)', 'int')
				])
				->whereStatus($status)
				->whereCreatedAt('BETWEEN', [min($statusDates).' 00:00:00', max($statusDates).' 23:59:59'])
				->group(new \Sql('DATE(createdAt)'))
				->getCollection(NULL, NULL, 'day')
				->getColumn('count', 'day');

		}

		return $days;

	}

	/**
	 * Ce que la liste montre sous cette recherche, à poser sur la requête qui suit.
	 */
	private static function applySearch(\Search $search): void {

		if($search->get('message')) {
			Error::model()->whereMessage('LIKE', '%'.$search->get('message').'%');
		}

		if($search->get('unexpected') === FALSE) {
			Error::model()->whereType('!=', Error::UNEXPECTED);
		}

		if($search->get('user')->notEmpty()) {
			Error::model()->whereUser($search->get('user'));
		}

		switch($search->get('type')) {
			case 'web' :
				Error::model()->whereType('NOT IN', [Error::ANDROID, Error::IOS]);
				break;
			case 'app' :
				Error::model()->whereType('IN', [Error::ANDROID, Error::IOS]);
				break;
		}

		Error::model()->where('
			(status = \''.Error::OPEN.'\') OR
			(status = \''.Error::CLOSE.'\' AND statusUpdatedAt > NOW() - INTERVAL 30 DAY)
		');

	}

}
?>

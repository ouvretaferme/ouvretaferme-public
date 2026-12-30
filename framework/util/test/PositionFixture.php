<?php
namespace util;

/**
 * Les leçons d'un module, rangées par `PositionLib` comme un Lib du produit range les siennes. Chaque geste ouvre et
 * valide sa transaction, dont le verrou de la liste a besoin.
 */
class PositionFixture {

	use PositionLib;

	protected static function getPositionModel(\Element $e): \learning\LessonModel {
		return \learning\Lesson::model()->whereChapter($e['chapter']);
	}

	protected static function getPositionLock(\Element $e): \learning\Chapter {
		return $e['chapter'];
	}

	public static function create(\learning\Lesson $e): void {

		\learning\Lesson::model()->beginTransaction();

			$e['position'] = self::getPositionNext($e);

			\learning\Lesson::model()->insert($e);

		\learning\Lesson::model()->commit();

	}

	public static function updatePositions(\learning\Chapter $eChapter, array $ids): void {
		self::writePositions(new \learning\Lesson(['chapter' => $eChapter]), $ids);
	}

	public static function incrementPosition(\learning\Lesson $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	public static function reorder(\learning\Chapter $eChapter): void {
		self::renumberPositions(new \learning\Lesson(['chapter' => $eChapter]));
	}

	/** Le rang suivant lu sans ouvrir de transaction, l'oubli que le trait doit refuser. */
	public static function getNext(\learning\Chapter $eChapter): int {
		return self::getPositionNext(new \learning\Lesson(['chapter' => $eChapter]));
	}

	/** Joue `$callback` dans la transaction d'un appelant, validée à la fin. */
	public static function inTransaction(\Closure $callback): void {

		\learning\Lesson::model()->beginTransaction();

			$callback();

		\learning\Lesson::model()->commit();

	}

}

/** Les mêmes leçons, dont la première porte le rang 1. */
class PositionFromOneFixture extends PositionFixture {

	#[\Override]
	protected static function getPositionFirst(): int {
		return 1;
	}

}

/** Les mêmes leçons, dont la liste se tient par ses propres lignes, comme celle d'un module sans parent. */
class PositionByRowsFixture extends PositionFixture {

	#[\Override]
	protected static function getPositionLock(\Element $e): \learning\Chapter {
		return new \learning\Chapter();
	}

}
?>

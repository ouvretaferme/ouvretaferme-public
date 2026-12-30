<?php
namespace learning;

/**
 * Les sous-thématiques, rangées dans leur thématique. Leur place se compte à l'intérieur de la
 * thématique, de zéro : `create()` pose la place suivante, et chaque retrait renumérote.
 */
class SubthemeLib extends SubthemeCrud {

	use \util\PositionLib;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['theme', 'name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	protected static function getPositionModel(\Element $e): SubthemeModel {
		return Subtheme::model()->whereTheme($e['theme']);
	}

	protected static function getPositionLock(\Element $e): Theme {
		return $e['theme'];
	}

	public static function getByTheme(Theme $eTheme): \Collection {

		if($eTheme->empty()) {
			return new \Collection();
		}

		// Le nom vient juste après l'id : une liste de choix lit le libellé d'un élément dans sa
		// deuxième propriété (`FormUi::getOptionValue()`).
		return Subtheme::model()
			->select(['id', 'name', 'theme', 'position'])
			->whereTheme($eTheme)
			->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Pose sur chaque sous-thématique le nombre de formations qui la portent (`courses`) : la
	 * colonne du panneau et le choix de l'entrée « Supprimer » le lisent.
	 */
	public static function fillCourses(\Collection $cSubtheme): void {

		if($cSubtheme->empty()) {
			return;
		}

		$cCourseCount = Course::model()
			->select([
				'subtheme',
				'courses' => new \Sql('COUNT(*)', 'int')
			])
			->whereSubtheme('IN', $cSubtheme)
			->group('subtheme')
			->getCollection(index: 'subtheme');

		foreach($cSubtheme as $eSubtheme) {
			$eSubtheme['courses'] = $cCourseCount[$eSubtheme['id']]['courses'] ?? 0;
		}

	}

	public static function create(Subtheme $e): void {

		Subtheme::model()->beginTransaction();

			$e['position'] = self::getPositionNext($e);

			parent::create($e);

		Subtheme::model()->commit();

	}

	public static function updatePositions(Theme $eTheme, array $ids): void {
		self::writePositions(new Subtheme(['theme' => $eTheme]), $ids);
	}

	/**
	 * Une sous-thématique que des formations portent encore ne se supprime pas : elles en changent
	 * d'abord, depuis leurs réglages.
	 */
	public static function delete(Subtheme $e): void {

		$e->expects(['theme']);

		Subtheme::model()->beginTransaction();

			self::lockPositions($e);

			// Lue sous verrou, la garde voit une formation validée ailleurs depuis l'instantané, et
			// aucune ne peut prendre la sous-thématique avant le commit.
			if(
				Course::model()
					->whereSubtheme($e)
					->option('for-update')
					->exists()
			) {
				Subtheme::model()->commit();
				Subtheme::fail('deleteUsed');
				return;
			}

			parent::delete($e);

			self::reorder($e['theme']);

		Subtheme::model()->commit();

	}

	/**
	 * Les sous-thématiques d'une thématique qui disparaît, fusionnée ou supprimée. Aucune formation
	 * ne les porte plus : une formation ne porte qu'une sous-thématique de sa thématique, et la
	 * fusion lui a donné une autre thématique, ce qui a vidé sa sous-thématique (`CourseLib::update()`).
	 */
	public static function deleteByTheme(Theme $eTheme): void {

		$cSubtheme = Subtheme::model()
			->select('id')
			->whereTheme($eTheme)
			->getCollection();

		foreach($cSubtheme as $eSubtheme) {
			parent::delete($eSubtheme);
		}

	}

	public static function reorder(Theme $eTheme): void {
		self::renumberPositions(new Subtheme(['theme' => $eTheme]));
	}

}
?>

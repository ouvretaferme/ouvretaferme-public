<?php
namespace note;

class NotebookLib extends NotebookCrud {

	use \util\PositionLib;

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	protected static function getPositionModel(\Element $e): NotebookModel {
		return Notebook::model()->whereStructure($e['structure']);
	}

	/**
	 * La ligne de la structure vit dans la base commune, que la connexion de la base de structure partage, et la
	 * transaction ouverte sur les carnets la tient donc aussi.
	 */
	protected static function getPositionLock(\Element $e): \structure\Structure {
		return $e['structure'];
	}

	protected static function getPositionFirst(): int {
		return 1;
	}

	/**
	 * Les carnets de la structure, dans l'ordre de leurs onglets.
	 */
	public static function getByStructure(\structure\Structure $eStructure): \Collection {

		return Notebook::model()
			->select(Notebook::getSelection())
			->whereStructure($eStructure)
			->sort([
				'position' => SORT_ASC,
				'id' => SORT_ASC
			])
			->getCollection(index: 'id');

	}

	public static function create(Notebook $e): void {

		$e->expects(['structure']);

		Notebook::model()->beginTransaction();

			$e['position'] = self::getPositionNext($e);

			parent::create($e);

		Notebook::model()->commit();

	}

	public static function incrementPosition(Notebook $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	/**
	 * Les notes du carnet passent dans « Non classé » avec lui, dans la même transaction : aucune note
	 * n'est effacée, et aucune ne reste rangée dans un carnet qui n'existe plus.
	 */
	public static function delete(Notebook $e): void {

		$e->expects(['id', 'structure']);

		Notebook::model()->beginTransaction();

			self::lockPositions($e);

			NoteLib::unclassifyByNotebook($e);

			parent::delete($e);

			self::renumberPositions($e);

		Notebook::model()->commit();

	}

}
?>

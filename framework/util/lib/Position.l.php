<?php
namespace util;

/**
 * Le rang des éléments d'une liste que l'on ordonne à la main (colonne `position`).
 *
 * Aucune contrainte de la base n'empêche deux éléments d'une liste de prendre le même rang, ce qui arrive quand deux
 * gestes simultanés lisent chacun les rangs d'avant l'écriture de l'autre. Chaque geste prend donc d'abord le verrou de
 * la liste, dont le Lib doit nommer la ligne (`getPositionLock()`). Un rangement lit ensuite par une lecture
 * verrouillante, qui rend la dernière version validée même quand la transaction ouverte par l'appelant a déjà figé son
 * instantané.
 *
 * La liste se désigne par un élément du module, enregistré ou non, qui porte ce qui la borne.
 */
trait PositionLib {

	/** Les éléments de la liste de `$e`, par les seules conditions qui la bornent. */
	abstract protected static function getPositionModel(\Element $e): \ModuleModel;

	/**
	 * L'élément dont la ligne porte le verrou de la liste de `$e`, vide quand la liste se tient par ses propres lignes. Une
	 * liste qui s'agrandit par `getPositionNext()` et qui peut être vide nomme toujours un élément, parce que deux
	 * premiers ajouts simultanés n'auraient aucune ligne à tenir et s'interbloqueraient.
	 */
	abstract protected static function getPositionLock(\Element $e): \Element;

	/** Le rang du premier élément. */
	protected static function getPositionFirst(): int {
		return 0;
	}

	/**
	 * Prend le verrou de la liste de `$e`, tenu jusqu'à la fin de la transaction. Une suppression doit le prendre avant
	 * sa première écriture, sans quoi elle tiendrait la ligne qu'elle retire pendant qu'un rangement, qui tient la
	 * liste, attend cette ligne.
	 */
	protected static function lockPositions(\Element $e): void {

		$eElementLock = static::getPositionLock($e);

		if($eElementLock->notEmpty()) {
			$eElementLock::model()->lockForUpdate($eElementLock);
			return;
		}

		// Hors transaction, le verrou tomberait à la fin de l'instruction sans rien dire, ce que `lockForUpdate()` refuse aussi
		if($e::model()->inCallerTransaction() === FALSE) {
			throw new \Exception(static::class.'::lockPositions() called outside a transaction');
		}

		// L'intervalle qui suit la dernière ligne est tenu avec les lignes, donc aucun élément ne s'ajoute à la liste
		static::getPositionModel($e)
			->select('id')
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

	}

	/**
	 * Le rang d'un élément ajouté en dernier, première lecture de la transaction qui l'écrit. Le compte n'est pas
	 * verrouillant, parce qu'il tiendrait sur une liste vide l'intervalle d'index où s'insèrent aussi les listes
	 * voisines, et que les premiers éléments de deux listes sans rapport s'interbloqueraient.
	 */
	protected static function getPositionNext(\Element $e): int {

		static::lockPositions($e);

		return static::getPositionFirst() + static::getPositionModel($e)->count();

	}

	/**
	 * Range la liste de `$e` dans l'ordre de `$ids`, qui doit nommer tous ses éléments et eux seuls. Un envoi partiel,
	 * venu d'un écran ouvert avant un ajout, laisserait deux éléments au même rang.
	 */
	protected static function writePositions(\Element $e, array $ids): void {

		$e::model()->beginTransaction();

			static::lockPositions($e);

			$cElement = static::getPositionModel($e)
				->select('id')
				->option('for-update')
				->getCollection();

			// À nombre égal, un doublon, un identifiant étranger, un texte ou une valeur imbriquée fait manquer un élément
			$positions = array_flip(array_filter(array_values($ids), is_int(...)));

			if(
				count($ids) !== $cElement->count() or
				array_diff($cElement->getIds(), array_keys($positions)) !== []
			) {

				// Rien n'est écrit, et un `rollBack()` déferait aussi ce que l'appelant a écrit dans sa transaction
				$e::model()->commit();

				$e::fail('positionsIncomplete');

				return;

			}

			foreach($cElement as $eElement) {

				$e::model()->update($eElement, [
					'position' => static::getPositionFirst() + $positions[$eElement['id']]
				]);

			}

		$e::model()->commit();

	}

	/**
	 * Échange `$e` avec son voisin du dessus (`-1`) ou du dessous (`1`), le plus proche dans ce sens, si bien qu'un rang
	 * laissé vide par une suppression ne l'arrête pas. Rien ne bouge quand aucun rang n'est plus petit, ou plus grand,
	 * que le sien, et ce n'est pas une erreur, parce qu'un clic peut partir d'un écran affiché avant un autre
	 * déplacement.
	 */
	protected static function swapPosition(\Element $e, int $increment): void {

		if($increment !== -1 and $increment !== 1) {
			return;
		}

		$e::model()->beginTransaction();

			static::lockPositions($e);

			$position = static::getPositionModel($e)
				->where('id', $e)
				->option('for-update')
				->getValue('position');

			$sort = ($increment === -1) ? SORT_DESC : SORT_ASC;

			$eElementNeighbour = static::getPositionModel($e)
				->select(['id', 'position'])
				->where('position', ($increment === -1) ? '<' : '>', $position)
				->sort(['position' => $sort, 'id' => $sort])
				->option('for-update')
				->get();

			if($eElementNeighbour->notEmpty()) {

				$e::model()->update($eElementNeighbour, [
					'position' => $position
				]);

				$e::model()->update($e, [
					'position' => $eElementNeighbour['position']
				]);

			}

		$e::model()->commit();

	}

	/**
	 * Renumérote la liste de `$e` sans trou, après un retrait. `getPositionNext()` compte les éléments, et un trou lui
	 * ferait rendre un rang déjà pris.
	 */
	protected static function renumberPositions(\Element $e): void {

		$e::model()->beginTransaction();

			static::lockPositions($e);

			$cElement = static::getPositionModel($e)
				->select('id')
				->sort(['position' => SORT_ASC, 'id' => SORT_ASC])
				->option('for-update')
				->getCollection();

			$position = static::getPositionFirst();

			foreach($cElement as $eElement) {

				$e::model()->update($eElement, [
					'position' => $position++
				]);

			}

		$e::model()->commit();

	}

}
?>

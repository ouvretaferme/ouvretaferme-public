<?php
namespace reference;

class ProductionLib extends ProductionCrud {

	private static ?\Collection $cProduction = NULL;

	/**
	 * Les ateliers, rangés par position et indexés par fqn. Seul un script de `migration/` écrit dans la table, et il
	 * efface la clé du cache.
	 *
	 * Une liste vide lève au lieu de passer : `structure\Production::getAll()` vide ferait dire à la communauté que chaque
	 * membre suit toutes les productions (`forum\Profile::followsAll()`), et le cache la garderait une heure.
	 */
	public static function getAll(): \Collection {

		if(self::$cProduction === NULL) {

			self::$cProduction = \Cache::redis()->query('reference-production-all', function() {

				$cProduction = Production::model()
					->select(Production::getSelection())
					->sort(['position' => SORT_ASC])
					->getCollection(index: 'fqn');

				if($cProduction->empty()) {
					throw new \Exception('referenceProduction is empty, migration/2026-12-17-productions-reference.php must be played');
				}

				return $cProduction;

			}, 3600);

		}

		return self::$cProduction;

	}

	/**
	 * Les ids des ateliers que ces fqn nomment, dans le même ordre. NULL sans liste, et dès qu'un seul fqn manque au
	 * référentiel : une liste amputée dirait autre chose que celle qu'elle traduit, et une liste vide veut dire « toutes les
	 * productions » pour une catégorie de la communauté.
	 *
	 * @param ?string[] $fqns
	 * @return ?int[]
	 */
	public static function getIdsByFqn(?array $fqns): ?array {

		if($fqns === NULL) {
			return NULL;
		}

		$cProduction = self::getAll();
		$ids = [];

		foreach($fqns as $fqn) {

			if($cProduction->offsetExists($fqn) === FALSE) {
				return NULL;
			}

			$ids[] = $cProduction[$fqn]['id'];

		}

		return $ids;

	}

	/**
	 * La liste d'ids `$ids` cite-t-elle l'un des ateliers que ces fqn nomment ? FALSE sans liste. Un fqn inconnu du référentiel
	 * lève : écrit dans le code, il ne répondrait jamais vrai.
	 *
	 * @param ?int[] $ids
	 * @param string[] $fqns
	 */
	public static function hasAny(?array $ids, array $fqns): bool {

		$idsWanted = self::getIdsByFqn($fqns) ?? throw new \Exception('Unknown production in '.implode(', ', $fqns));

		return (array_intersect($ids ?? [], $idsWanted) !== []);

	}

	/**
	 * Les fqn des ateliers que ces ids nomment, dans le même ordre, pour le logo d'un atelier et les gestes qui le nomment
	 * par son fqn. Un id absent du référentiel lève, comme `structure\ProductionUi::getById()`.
	 *
	 * @param int[] $ids
	 * @return string[]
	 */
	public static function getFqnsByIds(array $ids): array {

		$fqns = self::getAll()->getColumn('fqn', 'id');

		return array_map(fn(int $id) => $fqns[$id] ?? throw new \UnsupportedException('Unknown '.$id), $ids);

	}

}
?>

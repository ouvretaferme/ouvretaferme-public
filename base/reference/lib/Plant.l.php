<?php
namespace reference;

class PlantLib extends PlantCrud {

	// Plusieurs lecteurs prennent un même id dans plant\Plant ou dans cette table (NoteTargetLib::getByIds(), le plan de composition) : un modèle neuf ne doit jamais prendre l'id d'une copie.
	const ID_FLOOR = 1000000000;

	// Les espèces et variétés que crée une structure, dans sa base, prennent leurs ids au-dessus de tous les modèles,
	// neufs (`ID_FLOOR`) comme déplacés (ids venus de la table des copies).
	const ID_FLOOR_OWNED = 2000000000;

	/**
	 * Les espèces qu'une liste d'ids désigne, modèles et copies de `$eStructure` mêlés, indexées par id.
	 *
	 * Les deux tables ne partagent aucun id : `ID_FLOOR` les tient disjointes pour les modèles neufs, et les modèles
	 * déplacés gardent des ids venus de la table des copies. Une colonne que seule une copie porte (`vignette`) ne se
	 * lit pas sur un modèle, dont le `fqn` donne la vignette.
	 *
	 * Le modèle se lit d'abord parce que cette lecture ne connaît pas la structure : si les ids d'une copie rejoignaient un
	 * jour le plancher, une coïncidence rendrait le nom d'une espèce publique, jamais celui d'une autre structure. Une
	 * copie se lit dans la base de sa structure, où son id n'est unique que borné par elle.
	 */
	public static function getMixedByIds(\structure\Structure $eStructure, array $ids, array $select): \Collection {

		if($ids === []) {
			return new \Collection();
		}

		$cPlant = Plant::model()
			->select(array_values(array_filter($select, fn(string $property) => Plant::model()->hasProperty($property))))
			->whereId('IN', $ids)
			->getCollection(index: 'id');

		$idsOwned = array_values(array_diff($ids, $cPlant->getIds()));

		if($idsOwned !== []) {

			$cPlantOwned = \plant\Plant::model()
				->select($select)
				->whereStructure($eStructure)
				->whereId('IN', $idsOwned)
				->getCollection(index: 'id');

			foreach($cPlantOwned as $ePlantOwned) {
				$cPlant[$ePlantOwned['id']] = $ePlantOwned;
			}

		}

		return $cPlant->sort(['id' => SORT_ASC]);

	}

	/**
	 * Les espèces actives, par nom. Le référentiel en compte moins de deux cents : la liste se lit entière.
	 */
	public static function getActive(): \Collection {

		return Plant::model()
			->select(['id', 'name', 'fqn'])
			->whereStatus(Plant::ACTIVE)
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Les espèces actives dont le nom ou un alias contient `$query`, celles dont le nom commence par lui d'abord, comme
	 * la recherche d'une structure dans ses propres espèces (`\plant\PlantLib::applyWhereName()`, qui dit pourquoi l'alias
	 * porte la collation du nom).
	 *
	 * Un appelant qui ne propose qu'une partie du référentiel le dit ici, sans que le référentiel sache pourquoi :
	 * `$productions` nomme les ateliers, par leur fqn, dont l'un au moins doit être dans la liste de l'espèce,
	 * `$excluded` les `fqn` d'espèce écartés (`trial\TrialSetting::PLANT_PRODUCTIONS`).
	 */
	public static function search(string $query, int $limit, array $productions = [], array $excluded = []): \Collection {

		$productionIds = ProductionLib::getIdsByFqn($productions) ?? throw new \Exception('Unknown production in '.implode(', ', $productions));

		$contains = Plant::model()->format('%'.$query.'%');

		return Plant::model()
			->select(['id', 'name', 'fqn'])
			->whereStatus(Plant::ACTIVE)
			->where('name LIKE '.$contains.' OR aliases COLLATE utf8mb4_general_ci LIKE '.$contains)
			->where('JSON_OVERLAPS(productions, '.Plant::model()->format(json_encode($productionIds)).')', if: $productions !== [])
			->whereFqn('NOT IN', $excluded, if: $excluded !== [])
			->sort([
				new \Sql('IF(name LIKE '.Plant::model()->format($query.'%').', 1, 0) DESC'),
				'name' => SORT_ASC
			])
			->getCollection(0, $limit, index: 'id');

	}

}
?>

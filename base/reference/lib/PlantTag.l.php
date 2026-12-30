<?php
namespace reference;

/**
 * Le vocabulaire de tags par lesquels on décrit une variété.
 *
 * Une seule ligne par tag, quel que soit le nombre d'espèces qui l'emploient :
 * « rouge » ou « ronde » reviennent d'une espèce à l'autre et c'est bien le même
 * tag. Ce sont les espèces qui désignent ceux qui les concernent, dans
 * `Plant.tagsAccepted`.
 */
class PlantTagLib extends PlantTagCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['fqn', 'usage', 'name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	/**
	 * Les tags qui décrivent une espèce, dans l'ordre où elle les a acceptés :
	 * `tagsAccepted` va du plus structurant au plus anecdotique, et une liste de
	 * cases à cocher se lit d'autant mieux qu'elle suit cet ordre.
	 *
	 * Les tags acceptés vivent sur la ligne du référentiel, pas sur la copie que
	 * possède chaque structure : on part donc de la référence de l'espèce. Une espèce
	 * de structure sans référence n'a pas de tags.
	 */
	public static function getByPlant(\plant\Plant $ePlant): \Collection {

		$ePlantReference = PlantVarietyNameLib::getPlantReference($ePlant);

		if($ePlantReference->empty()) {
			return new \Collection();
		}

		$ePlantReference = Plant::model()
			->select(['id', 'tagsAccepted'])
			->whereId($ePlantReference)
			->get();

		if(
			$ePlantReference->empty() or
			$ePlantReference['tagsAccepted'] === []
		) {
			return new \Collection();
		}

		return PlantTag::model()
			->select(PlantTag::getSelection())
			->whereId('IN', $ePlantReference['tagsAccepted'])
			->getCollection();

	}

	/**
	 * Le `fqn` de chaque tag, `[id => fqn]`, puis ceux des variétés de référence `$varietyIds`, `[id de variété => fqns]`, en une
	 * requête. Une variété de référence sans tag n'est pas dans le second.
	 */
	public static function getFqns(array $varietyIds): array {

		// Aucune variété ne porte l'identifiant 0 : sans variété à lire, le vocabulaire sort seul
		$cPlantTag = PlantTag::model()
			->select(['id', 'fqn', 'variety' => new \Sql('m2.id', 'int')])
			->join(PlantVariety::model(), 'm2.id IN ('.implode(', ', $varietyIds ?: [0]).') AND JSON_CONTAINS(m2.tags, CAST(m1.id AS JSON))', 'LEFT')
			->getCollection();

		$fqns = [];
		$fqnsByVariety = [];

		foreach($cPlantTag as $ePlantTag) {

			$fqns[$ePlantTag['id']] = $ePlantTag['fqn'];

			if($ePlantTag['variety'] !== NULL) {
				$fqnsByVariety[$ePlantTag['variety']][] = $ePlantTag['fqn'];
			}

		}

		return [$fqns, $fqnsByVariety];

	}

}
?>

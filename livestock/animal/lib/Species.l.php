<?php
namespace animal;

class SpeciesLib extends SpeciesCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'color', 'production'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {

		// Une copie du référentiel garde l'atelier qu'il lui donne : seuls son nom et sa couleur sont à la structure.
		return fn(Species $e) => $e->isOwner() ? ['name', 'color', 'production'] : ['name', 'color'];

	}

	/**
	 * Recopie chez la structure les espèces du référentiel qu'elle n'a pas encore, par leur `fqn` et par leur nom : une
	 * espèce privée déjà nommée comme une espèce du référentiel garde sa place, et une copie concurrente (création de la
	 * structure, `MigrateLib::do382()`, script de `migration/`) ne lève rien.
	 *
	 * Sort sans rien faire tant que le référentiel est absent ou vide : avant son script, toute connexion d'une
	 * structure passe par `do382()`, et toute création par `StructureLib::createProduction()`.
	 */
	public static function duplicateMissing(\structure\Structure $eStructure): void {

		$mReference = \reference\AnimalSpecies::model();

		// La table manque entre le déploiement et son script, et au bac à sable tant que le référentiel n'y est pas envoyé

		if(
			\data\SchemaLib::hasTable($mReference->getDatabase(), $mReference->getTable()) === FALSE or
			$mReference->exists() === FALSE
		) {
			return;
		}

		$cSpeciesReference = $mReference
			->select(\reference\AnimalSpecies::getSelection())
			->sort('name')
			->getCollection();

		// Lecture de toute la table, sans index : la base de la structure ne porte que ses propres espèces.
		$cSpecies = Species::model()
			->select(['fqn', 'name'])
			->whereStructure($eStructure)
			->getCollection();

		$fqns = array_filter($cSpecies->getColumn('fqn'));
		$names = array_map(self::getNameKey(...), $cSpecies->getColumn('name'));

		$cSpecies = new \Collection();

		foreach($cSpeciesReference as $eSpeciesReference) {

			if(
				in_array($eSpeciesReference['fqn'], $fqns, TRUE) or
				in_array(self::getNameKey($eSpeciesReference['name']), $names, TRUE)
			) {
				continue;
			}

			// `build()` est sans objet : la copie reprend tel quel un référentiel écrit par OTF, sans saisie à valider.
			$cSpecies[] = new Species([
				...$eSpeciesReference->extracts(['name', 'fqn', 'color', 'production', 'status']),
				'reference' => $eSpeciesReference,
				'structure' => $eStructure,
			]);

		}

		if($cSpecies->empty()) {
			return;
		}

		// Le nom se compare sous la collation de la colonne, qui ignore aussi les accents : un doublon que la
		// comparaison ci-dessus laisse passer, ou qu'une copie concurrente vient d'écrire, se saute.
		Species::model()
			->option('add-ignore')
			->insert($cSpecies);

	}

	private static function getNameKey(string $name): string {
		return mb_strtolower(trim($name));
	}

	/**
	 * Les ateliers d'élevage du référentiel, ceux qu'une espèce peut citer, dans l'ordre de l'écran des ateliers.
	 */
	public static function getProductions(): \Collection {
		return \reference\ProductionLib::getAll()->find(fn(\reference\Production $e) => $e['domain'] === \reference\Production::ANIMAL);
	}

	/**
	 * @return array{active: int, inactive: int}
	 */
	public static function countByStructure(\structure\Structure $eStructure): array {

		return Species::model()
			->select([
				// SUM() d'aucune ligne vaut NULL : une structure sans espèce en compte 0
				Species::ACTIVE => new \Sql('COALESCE(SUM(status = "'.Species::ACTIVE.'"), 0)', 'int'),
				Species::INACTIVE => new \Sql('COALESCE(SUM(status = "'.Species::INACTIVE.'"), 0)', 'int')
			])
			->whereStructure($eStructure)
			->get()
			->getArrayCopy() ?: [Species::ACTIVE => 0, Species::INACTIVE => 0];

	}

	public static function getByStructure(\structure\Structure $eStructure, string $status): \Collection {

		// Lecture et tri de toute la table, sans index : la base de la structure ne porte que ses propres espèces.
		return Species::model()
			->select(Species::getSelection() + [
				'breeds' => Breed::model()
					->whereStructure($eStructure)
					->group('species')
					->delegateProperty('species', new \Sql('COUNT(*)', 'int'), fn($value) => $value ?? 0),
			])
			->whereStructure($eStructure)
			->whereStatus($status)
			->sort('name')
			->getCollection(NULL, NULL, 'id');

	}

	public static function create(Species $e): void {

		try {
			parent::create($e);
		} catch(\DuplicateException) {
			Species::fail('name.duplicate');
		}

	}

	public static function update(Species $e, array $properties): void {

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {
			Species::fail('name.duplicate');
		}

	}

	public static function delete(Species $e): void {

		$e->expects(['id', 'structure', 'fqn']);

		$e['breeds'] = BreedLib::countBySpecies($e);

		if($e->acceptDelete() === FALSE) {
			Species::fail('deleteUsed');
			return;
		}

		parent::delete($e);

	}

}
?>

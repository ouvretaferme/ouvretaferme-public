<?php
namespace structure;

class ProductionLib extends ProductionCrud {

	use \ModuleDeferred;

	public static function getPropertiesCreate(?string $origin = NULL): \Closure|array {

		return array_merge(['fqn'], self::getPropertiesUpdate($origin));

	}

	/**
	 * fqn décide des champs qu'un atelier accepte (cf Production::getOptions()) : il s'échange en
	 * supprimant l'atelier, pas en le renommant.
	 */
	public static function getPropertiesUpdate(?string $origin = NULL): \Closure|array {

		return [
			'area', 'areaGreenhouse', 'organic', 'startedAt', 'description',
			'mechanisation'
		];

	}

	public static function create(Production $e): void {

		$e->expects(['structure']);

		self::prepareProduction($e);

		try {
			parent::create($e);
		} catch(\DuplicateException) {
			Production::fail('fqn.duplicate');
			return;
		}

		StructureLib::synchronizeDefaultLogo($e['structure']);

		self::deleteCache($e['structure']);

	}

	public static function delete(Production $e): void {

		$e->expects(['structure']);

		parent::delete($e);

		StructureLib::synchronizeDefaultLogo($e['structure']);

		self::deleteCache($e['structure']);

	}

	public static function createCollection(\Collection $cProduction): void {

		foreach($cProduction as $eProduction) {
			self::prepareProduction($eProduction);
		}

		Production::model()->insert($cProduction);

	}

	/**
	 * `production` cite par son id l'atelier du référentiel que `fqn` nomme, et s'écrit avec lui à chaque création. Un
	 * métier absent du référentiel la laisse vide, comme `build()` refuse ce métier à l'écran et à l'API.
	 */
	private static function prepareProduction(Production $e): void {

		$e->expects(['fqn']);

		$cProductionReference = \reference\ProductionLib::getAll();

		$e['production'] = $cProductionReference->offsetExists($e['fqn']) ? $cProductionReference[$e['fqn']] : new \reference\Production();

	}

	public static function replaceCollection(Structure $eStructure, \Collection $cProduction): void {

		Production::model()->beginTransaction();

			Production::model()
				->whereStructure($eStructure)
				->delete();

			self::createCollection($cProduction);

			StructureLib::synchronizeDefaultLogo($eStructure);

		Production::model()->commit();

		self::deleteCache($eStructure);

	}

	public static function update(Production $eProduction, array $properties): void {

		parent::update($eProduction, $properties);

		self::deleteCache($eProduction['structure']);

	}

	public static function deferred(\structure\Structure $eStructure): \Collection {

		return \Cache::redis()->query(self::getCacheKey($eStructure), function() use ($eStructure) {

			return Production::model()
				->select(ProductionElement::getSelection())
				->whereStructure($eStructure)
				->sort([
					'id' => SORT_ASC
				])
				->getCollection(index: 'id');

		}, 86400);

	}

	public static function delegateByStructure(): ProductionModel {

		return Production::model()
			->select(Production::getSelection())
			->delegateCollection('structure');

	}

	public static function getByStructure(Structure $eStructure): \Collection {

		return self::deferred($eStructure);

	}

	/**
	 * ⚠️ Lit la table et non le cache de `deferred()`, tenu 24 h par structure : une lecture de
	 * cache par ferme d'un groupe ne vaut pas cette requête.
	 *
	 * ⚠️ `UNIQUE ["structure", "fqn"]` : une ferme porte plusieurs ateliers, et
	 * `getCollection(index: 'structure')` n'en garderait qu'un.
	 */
	public static function getByStructures(\Collection $cStructure): \Collection {

		if($cStructure->empty()) {
			return new \Collection();
		}

		$cProduction = Production::model()
			->select(Production::getSelection())
			->whereStructure('IN', $cStructure)
			->getCollection();

		$ccProduction = new \Collection();

		foreach($cProduction as $eProduction) {

			$structure = $eProduction['structure']['id'];

			if($ccProduction->offsetExists($structure) === FALSE) {
				$ccProduction[$structure] = new \Collection();
			}

			$ccProduction[$structure][] = $eProduction;

		}

		return $ccProduction;

	}

	/**
	 * Le domaine que le choix des ateliers (`ProductionUi::chooseDomains()`) ouvre d'office : le premier qui porte un
	 * atelier de la ferme, sinon les cultures.
	 *
	 * @return string[] Les métiers du domaine
	 */
	public static function getDomainOpen(\Collection $cProduction): array {

		foreach(Production::DOMAINS as $domain) {

			if($cProduction->contains(fn(Production $eProduction) => $eProduction->isDomain($domain))) {
				return Production::getByDomain($domain);
			}

		}

		return Production::getByDomain(\reference\Production::CROP);

	}

	public static function buildFromInput(Structure $eStructure, array $input, bool $errorIfEmpty): \Collection {

		$productions = (array)($input['fqn'] ?? []);

		if(count($productions) === 0) {

			if($errorIfEmpty) {
				Production::fail('createEmpty');
			}

			return new \Collection();
		}

		$cProduction = new \Collection();

		$positions = array_keys($productions);

		$properties = self::getPropertiesCreate();

		foreach($positions as $position) {

			if($input['fqn'][$position] === '') {
				continue;
			}

			$eProduction = new Production([
				'structure' => $eStructure
			]);

			$eProduction->buildIndex($properties, $input, $position, new \PropertyList('create'));

			$cProduction[$position] = $eProduction;

		}

		return $cProduction;

	}

	/**
	 * ⚠️ Publique parce qu'un écrivain hors Lib en a besoin : un script de `page/configure/` écrit
	 * en direct par le modèle — c'est la règle du dépôt — et contourne donc aussi les caches que
	 * les Libs entretiennent. Ceux-là ne se réparent pas seuls : la copie d'une ferme école a
	 * laissé pendant 24 h un cache vide sur des lignes bien écrites.
	 *
	 * Dans une transaction, le cache s'efface deux fois : tout de suite, pour que l'écrivain relise ce qu'il vient
	 * d'écrire, et après la validation, une autre requête ayant pu le remplir entre-temps des lignes d'avant, gardées
	 * alors 24 h (`RoleLib::deleteCache()`).
	 */
	public static function deleteCache(Structure $eStructure): void {

		if(Production::model()->inTransaction()) {
			\Cache::redis()->delete(self::getCacheKey($eStructure));
		}

		Production::model()->afterCommit('structure-productions-'.$eStructure['id'], fn() => \Cache::redis()->delete(self::getCacheKey($eStructure)));

	}

	private static function getCacheKey(Structure $eStructure): string {
		return 'structure-production-'.$eStructure['id'];
	}

}

<?php
namespace plant;

/**
 * Plant basic functions
 */
class PlantLib extends PlantCrud {

	use \Notifiable;

	public static function getVegetableByUsage(\structure\Structure $eStructure): \Collection {

		$cPlant = \series\Cultivation::model()
			->select([
				'plant' => PlantElement::getSelection(),
				'total' => new \Sql('COUNT(*)', 'int'),
			])
			->whereStructure($eStructure)
			->group(['plant'])
			// Départage nécessaire : sans lui, les nombreuses égalités d'usage laissent
			// MySQL libre de changer l'ordre d'une requête à l'autre, et la navigation
			// par flèches ne ramène plus sur la même espèce.
			->sort(new \Sql('total DESC, plant ASC'))
			->getColumn('plant')
			// Une culture peut citer une espèce que la base ne porte plus : celle-ci n'a que son id, et sort avant toute lecture.
			->find(fn(Plant $ePlant) => $ePlant->offsetExists('structure'));

		self::reportWithoutProductions($cPlant);

		return $cPlant->find(fn(Plant $ePlant) => $ePlant->acceptRating());

	}

	/**
	 * Les espèces qu'une structure peut évaluer, chacune portant les critères que la
	 * communauté retient pour elle.
	 *
	 * Le bloc s'affiche sur deux écrans, la page des critères et celle des variétés
	 * préférées : la sélection vit donc ici, faute de quoi les deux pages en tiendraient
	 * chacune leur version et divergeraient au premier changement.
	 *
	 * Ordre alphabétique et non par usage : sur une vue d'ensemble, on vient chercher
	 * une espèce qu'on a en tête, et c'est son nom qu'on connaît.
	 */
	public static function getForCriteria(\structure\Structure $eStructure): \Collection {

		$cPlant = self::getVegetableByUsage($eStructure);

		$cPlant->sort(fn(Plant $ePlant1, Plant $ePlant2) => \L::getCollator()->compare($ePlant1['name'], $ePlant2['name']));

		$criteriaReference = \reference\PlantCriterionLib::getReferenceByPlant($cPlant);

		foreach($cPlant as $ePlant) {
			$ePlant['criteriaReference'] = $criteriaReference[$ePlant['id']];
		}

		return $cPlant;

	}

	/**
	 * Les espèces représentées dans une liste de variétés, chacune portant le nombre
	 * de variétés qu'elle y apporte.
	 *
	 * Rien à interroger : les variétés portent déjà leur espèce. L'ordre de la liste
	 * est repris tel quel, de sorte que le sélecteur de l'écran de notation s'ouvre
	 * sur la même espèce que la variété affichée.
	 */
	public static function getByVariety(\Collection $cVariety): \Collection {

		$cPlant = new \Collection();

		foreach($cVariety as $eVariety) {

			$ePlant = $eVariety['plant'];

			if($ePlant->empty()) {
				continue;
			}

			if($cPlant->offsetExists($ePlant['id'])) {
				$cPlant[$ePlant['id']]['varieties']++;
			} else {
				$cPlant[$ePlant['id']] = $ePlant->merge(['varieties' => 1]);
			}

		}

		return $cPlant;

	}

	/**
	 * Les espèces des structures de `$cStructure` qui ne sont la copie d'aucune espèce de référence,
	 * `[id de structure => Collection d'espèces indexée par id]`, rangées par structure pour la même
	 * raison que `getByStructures()`. C'est la liste courte : une structure reçoit chaque espèce de
	 * référence par copie (`duplicateForStructure()`) et ne crée les autres qu'à la main.
	 */
	public static function getWithoutReferenceByStructures(\Collection $cStructure): array {

		return \structure\StructureLib::runByStructures($cStructure, fn(\structure\Structure $eStructure) => Plant::model()
			->select(['id', 'structure'])
			->whereStructure($eStructure)
			->where('reference IS NULL')
			->getCollection(index: 'id'));

	}

	/**
	 * Les espèces des structures de `$cStructure` qui portent un `fqn` et au moins un critère de
	 * notation, `[id de structure => Collection d'espèces indexée par id]`, rangées par structure
	 * pour la même raison que `getByStructures()`.
	 */
	public static function getWithCriteriaByStructures(\Collection $cStructure): array {

		return \structure\StructureLib::runByStructures($cStructure, fn(\structure\Structure $eStructure) => Plant::model()
			->select(['id', 'fqn', 'structure', 'criteria'])
			->whereStructure($eStructure)
			->whereFqn('!=', NULL)
			->where('JSON_LENGTH(criteria) > 0')
			->getCollection(index: 'id'));

	}

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'color', 'family', 'cycle', 'plantsSafetyMargin', 'seedsSafetyMargin'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {
		return function(Plant $e) use($origin) {

			if($origin === 'crate') {
				return ['crateWeight'];
			}

			if($e->isOwner()) {
				$properties = ['name', 'color', 'family', 'cycle', 'plantsSafetyMargin', 'seedsSafetyMargin'];
			} else {
				$properties = ['name', 'color', 'plantsSafetyMargin', 'seedsSafetyMargin'];
			}

			// `ModuleApi` exige dans le corps toute propriété de la liste : l'API la rendrait
			// obligatoire à chaque modification.
			if($origin !== 'api') {
				$properties[] = 'storage';
			}

			if($origin !== 'api' and PlantLib::acceptCriteria($e)) {
				$properties[] = 'criteria';
			}

			return $properties;

		};
	}

	/**
	 * Les critères d'une espèce entrent dans le classement de la communauté, qui ne parle que de légumes : il y faut une
	 * espèce légumière et une structure qui en cultive. La garde lit le type et les productions de la structure, qu'un
	 * délégué ne garantit pas au-delà de son id : la structure se relit.
	 */
	public static function acceptCriteria(Plant $e): bool {

		return (
			$e->acceptRating() and
			$e['structure']->notEmpty() and
			\structure\StructureLib::getById($e['structure'])->acceptVegetable()
		);

	}

	public static function getFromQuery(string $query, \structure\Structure $eStructure, \Search $search = new \Search(), ?array $properties = []): \Collection {

		if(strpos($query, '#') === 0 and ctype_digit(substr($query, 1))) {

			Plant::model()->whereId(substr($query, 1));

		} else if($query !== '') {

			self::applyWhereName(Plant::model(), $query);

		} else {
			Plant::model()->sort('name');
		}

		if($search->get('ids')) {
			Plant::model()->whereId('IN', $search->get('ids'));
		}

		return Plant::model()
			->select($properties ?: Plant::getSelection())
			->whereStructure($eStructure)
			->whereStatus(Plant::ACTIVE)
			->getCollection();

	}

	/**
	 * Les espèces du référentiel dont le nom ou un alias contient la recherche, rangées comme celles
	 * d'une structure. Pour une donnée qui cite une espèce du référentiel et non sa copie
	 * (`quotation\Quotation.plant`) : une copie porte un id à elle, et sa référence dans une autre
	 * colonne.
	 */
	public static function getReferenceFromQuery(string $query): \Collection {

		$mPlant = \reference\Plant::model();

		if($query !== '') {
			self::applyWhereName($mPlant, $query);
		} else {
			$mPlant->sort('name');
		}

		return $mPlant
			->select(['id', 'name', 'fqn'])
			->whereStatus(\reference\Plant::ACTIVE)
			->getCollection();

	}

	/**
	 * Les espèces dont le nom ou un alias contient `$query`. L'alias se compare sous la collation du nom : la colonne
	 * `aliases` distingue les majuscules et les accents, et « yacon » ne trouverait pas « Yacón ». Aucune des deux
	 * comparaisons ne se sert d'un index.
	 */
	private static function applyWhereName(\ModuleModel $mPlant, string $query): void {

		$mPlant
			->where('
					aliases COLLATE utf8mb4_general_ci LIKE '.\structure\Structure::model()->format('%'.$query.'%').' OR
					name LIKE '.\structure\Structure::model()->format('%'.$query.'%').'
				')
			->sort([
				new \Sql('
						IF(
							name LIKE '.\structure\Structure::model()->format($query.'%').',
							3,
							IF(
								name LIKE '.\structure\Structure::model()->format('%'.$query.'%').',
								2,
								IF(aliases COLLATE utf8mb4_general_ci LIKE '.\structure\Structure::model()->format('%'.$query.'%').', 1, 0)
							)
						) DESC'),
				'name' => SORT_ASC
			]);

	}

	public static function getStorageDefault(Plant $ePlant): int {

		if($ePlant['reference']->empty()) {
			return 0;
		}

		return \reference\Plant::model()
			->select(['storage'])
			->whereId($ePlant['reference'])
			->get()['storage'];

	}

	public static function duplicateForStructure(\structure\Structure $eStructure): void {

		$cPlantReference = \reference\Plant::model()
			->select(\reference\Plant::getSelection())
			->getCollection();

		$cPlant = new \Collection();

		foreach($cPlantReference as $ePlantReference) {
			$cPlant[] = self::getCopy($eStructure, $ePlantReference);
		}

		Plant::model()->insert($cPlant);

	}

	/**
	 * La copie chez la structure d'une seule espèce du référentiel, qu'elle n'a pas : celle qu'un geste lui fait
	 * prendre (la reprise du plan de paniers au prévisionnel, `ForecastLib::updateFromComposition()`).
	 */
	public static function duplicateReference(\structure\Structure $eStructure, \reference\Plant $ePlantReference): Plant {

		$ePlantReference = \reference\Plant::model()
			->select(\reference\Plant::getSelection())
			->whereId($ePlantReference)
			->get();

		$ePlant = self::getCopy($eStructure, $ePlantReference);

		Plant::model()->insert($ePlant);

		return $ePlant;

	}

	private static function getCopy(\structure\Structure $eStructure, \reference\Plant $ePlantReference): Plant {

		// `build()` est sans objet : la copie reprend tel quel un référentiel écrit par OTF, sans saisie à valider.
		return new Plant([
			...$ePlantReference->extracts(['name', 'fqn', 'aliases', 'color', 'family', 'cycle', 'organ', 'usageVegetable', 'usageFruit', 'usageSmallFruit', 'usageFlower', 'usageAromatic', 'usageMushroom', 'usageField', 'productions', 'status']),
			'reference' => $ePlantReference,
			'structure' => $eStructure,
			// Cette information ne vit que sur le référentiel.
			'tagsAccepted' => [],
			// Sur l'espèce de référence, `criteria` est le classement communautaire, pas un
			// choix : le recopier ferait voter la structure pour des critères qu'elle n'a
			// pas retenus. Elle les voit comme suggestions via `criteriaReference`.
			'criteria' => [],
			// NULL suit la durée de l'espèce de référence : recopiée, elle passerait pour un
			// réglage de la structure, qu'une révision du référentiel ne toucherait plus.
			'storage' => NULL,
		]);

	}

	public static function countByStructure(\structure\Structure $eStructure): array {

		return Plant::model()
			->select([
				// SUM() d'aucune ligne vaut NULL : une structure sans espèce en compte 0
				Plant::ACTIVE => new \Sql('COALESCE(SUM(status = "'.Plant::ACTIVE.'"), 0)', 'int'),
				Plant::INACTIVE => new \Sql('COALESCE(SUM(status = "'.Plant::INACTIVE.'"), 0)', 'int')
			])
			->whereStructure($eStructure)
			->get()
			->getArrayCopy() ?: [Plant::ACTIVE => 0, Plant::INACTIVE => 0];

	}

	public static function getByStructure(\structure\Structure $eStructure, mixed $id = NULL, bool $selectMetadata = FALSE, ?array $properties = NULL, \Search $search = new \Search()): \Collection|\Element {

		$expects = 'collection';

		if($id !== NULL) {
			$expects = 'element';
			Plant::model()->whereId($id);
		}

		if($selectMetadata) {

			Plant::model()
				->select([
					'varieties' => Variety::model()
						->whereStructure($eStructure)
						->group('plant')
						->delegateProperty('plant', new \Sql('COUNT(*)', 'int')),
					'sizes' => Size::model()
						->whereStructure($eStructure)
						->group('plant')
						->delegateProperty('plant', new \Sql('COUNT(*)', 'int'))
				]);

		}

		if($search->get('name')) {
			self::applyWhereName(Plant::model(), $search->get('name'));
		}

		if($search->get('status')) {
			Plant::model()->whereStatus($search->get('status'));
		} else {
			Plant::model()->whereStatus(Plant::ACTIVE);
		}

		Plant::model()
			->select($properties ?? Plant::getSelection())
			->whereId($search->get('id'), if: $search->get('id'))
			->whereId('IN', $search->get('ids'), if: $search->get('ids'))
			->whereStructure($eStructure)
			->whereFamily($search->get('family'), if: $search->get('family')?->notEmpty())
			->sort('name');

		if($expects === 'element') {
			return Plant::model()->get();
		} else {
			return Plant::model()->getCollection(NULL, NULL, 'id');
		}

	}

	/**
	 * Les espèces demandées, `[id de structure => Collection d'espèces indexée par id et rangée par nom]`,
	 * `$plantIdsByStructure` donnant `[id de structure => [id d'espèce, …]]`, chaque espèce portant `$properties`.
	 *
	 * Rangé par structure parce qu'un id d'espèce n'est unique que borné par sa structure.
	 */
	public static function getByStructures(array $plantIdsByStructure, array $properties): array {

		$cStructure = new \Collection();

		foreach(array_keys($plantIdsByStructure) as $structureId) {
			$cStructure[$structureId] = new \structure\Structure(['id' => $structureId]);
		}

		return \structure\StructureLib::runByStructures($cStructure, function(\structure\Structure $eStructure) use($plantIdsByStructure, $properties) {

			if($plantIdsByStructure[$eStructure['id']] === []) {
				return new \Collection();
			}

			return Plant::model()
				->select(['id', 'structure', ...$properties])
				->whereStructure($eStructure)
				->whereId('IN', $plantIdsByStructure[$eStructure['id']])
				->sort(['name' => SORT_ASC, 'id' => SORT_ASC])
				->getCollection(index: 'id');

		});

	}

	/**
	 * Une seule erreur pour toute la collection, qui nomme les espèces dont la liste des ateliers est à NULL et leurs
	 * structures. Ces espèces ne relèvent d'aucun atelier jusqu'à leur reprise, ce qui ne se voit sur aucun écran.
	 */
	public static function reportWithoutProductions(\Collection $cPlant): void {

		$plants = [];

		foreach($cPlant as $ePlant) {

			$ePlant->expects(['structure', 'productions']);

			if($ePlant['productions'] === NULL) {
				$plants[$ePlant['structure']['id'].':'.$ePlant['id']] = $ePlant['id'].' (structure '.$ePlant['structure']['id'].')';
			}

		}

		if($plants !== []) {
			\dev\ErrorPhpLib::handleException(new \Exception('Plants without productions: '.implode(', ', $plants)));
		}

	}

	/**
	 * Les ids des ateliers où l'espèce se cultive, dans l'ordre de `Plant::getProductions()`. NULL, « pas traduite », dès
	 * qu'un atelier manque au référentiel : une liste amputée passerait pour entière.
	 */
	public static function getProductionIds(Plant $e): ?array {

		$fqns = $e->getProductions();

		if($fqns === []) {
			return [];
		}

		$ids = \reference\Production::model()
			->select(['id', 'fqn'])
			->whereFqn('IN', $fqns)
			->getCollection()
			->getColumn('id', 'fqn');

		if(count($ids) < count($fqns)) {
			return NULL;
		}

		return array_map(fn(string $fqn) => $ids[$fqn], $fqns);

	}

	/**
	 * Une espèce saisie sous un autre nom d'une espèce du référentiel y renvoie (`PlantReferenceLib::getByName()`), que la
	 * structure en ait la copie ou non. Celle dont la référence ou le `fqn` est déjà choisi le garde.
	 */
	public static function create(Plant $e): void {

		$e->add([
			'fqn' => NULL,
			'reference' => new \reference\Plant(),
			'family' => new \reference\PlantFamily(),
			// Aucun écran ne saisit les usages d'une espèce créée à la main.
			...array_fill_keys(PlantReferenceLib::USAGES, FALSE),
		]);

		self::linkByName($e);

		$e['productions'] = self::getProductionIds($e);

		try {

			parent::create($e);

		} catch(\DuplicateException) {
			Plant::fail('name.duplicate');
		}

	}

	/**
	 * Une espèce écrite avec son nom, renommée ou non, prend la référence que ce nom désigne si elle n'en a pas, et ses lignes
	 * de paniers la suivent. Elle ne la perd jamais : ses variétés, ses votes et le registre s'appuient déjà dessus.
	 */
	public static function update(Plant $e, array $properties): void {

		$e->expects(['structure']);

		Plant::model()->beginTransaction();

		$propertiesLinked = [];

		if(in_array('name', $properties, TRUE)) {

			// Ce que l'appelant écrit passe devant la base
			$propertiesReloaded = array_diff(['fqn', 'reference', 'family'], $properties);

			if($propertiesReloaded === [] or Plant::model()->reloadForUpdate($e, $propertiesReloaded)) {
				$propertiesLinked = self::linkByName($e);
			}

		}

		try {
			parent::update($e, array_values(array_unique([...$properties, ...$propertiesLinked])));
		} catch(\DuplicateException) {
			Plant::model()->commit();
			// Rien n'est écrit : l'élément rend la référence et la famille posées, toutes deux vides avant
			$e->merge(array_intersect_key(['reference' => new \reference\Plant(), 'family' => new \reference\PlantFamily()], array_flip($propertiesLinked)));
			Plant::fail('name.duplicate');
			return;
		}

		if($propertiesLinked !== []) {
			\toolbox\CompositionSpeciesLib::moveToReference($e['structure']);
		}

		Plant::model()->commit();

	}

	/** Rend les propriétés posées, aucune quand l'espèce tient déjà du référentiel ou que son nom n'y désigne rien. */
	private static function linkByName(Plant $e): array {

		if($e['fqn'] !== NULL or $e['reference']->notEmpty()) {
			return [];
		}

		$ePlantReference = PlantReferenceLib::getByName($e['name']);

		return $ePlantReference->empty() ? [] : PlantReferenceLib::setReference($e, $ePlantReference);

	}

	public static function prepareCrateWeight(Plant $e, array $input): void {

		$e->expects(['structure', 'crateWeight']);

		$posted = (($input['crateWeight'] ?? '') !== '');

		if($e->assertWrite() and ($posted or $e['crateWeight'] === NULL)) {
			$e->build(self::getPropertiesUpdate('crate')($e), $input);
		} else if($e['crateWeight'] === NULL) {
			Plant::fail('crateWeight.denied');
		}

	}

	// Les ventes de l'année des produits de l'espèce, que seule la fiche lit (`PlantUi`) : sans
	// l'application de commercialisation, l'espèce n'en porte pas.
	public static function loadDisplay(\structure\Structure $eStructure, Plant $e): void {

		if(\structure\StructureSetting::hasCommercialisationApp()) {
			$e['cItemYear'] = \selling\AnalyzeLib::getProductsYear($eStructure, \product\ProductLib::getByPlant($e));
		}

	}

	// Les compositions de panier, les prix au détail et les saisons de vente de la bibliothèque de
	// cultures se lisent dans les ventes de tout le parc : sans l'application de commercialisation,
	// rien ne se projette.
	public static function projectCommunity(): void {

		if(\structure\StructureSetting::hasCommercialisationApp()) {
			\selling\CompositionProjectionLib::project();
			\selling\PriceProjectionLib::project();
			\selling\SaleProjectionLib::project();
		}

	}

	/**
	 * L'espèce portée par un rapport d'analyse. Le package analyze y répond, et il est absent de la
	 * version publique.
	 */
	public static function isUsed(Plant $e): bool {

		if(\structure\StructureSetting::hasAnalyzePackage() === FALSE) {
			return FALSE;
		}

		return in_array(TRUE, self::notify('isUsed', $e), TRUE);

	}

	/**
	 * L'usage de l'espèce se lit dans la transaction qui la supprime, en lecture verrouillante : lu avant, une culture,
	 * une variété ou une intervention posée entre-temps garderait l'espèce supprimée, et une lecture simple rendrait
	 * l'instantané de la transaction de l'appelant (décidé le 2026-12-18).
	 */
	public static function delete(Plant $e): void {

		$e->expects(['id', 'structure']);

		Plant::model()->beginTransaction();

		$isReloaded = Plant::model()->reloadForUpdate($e, ['structure', 'reference']);

		// Verrouillé avant les cultures des séries, dans l'ordre où `SequenceLib::delete()` écrit les deux tables : dans
		// l'autre, les deux suppressions s'attendraient. Son refus vient après celui des autres usages.
		$isUsedInSequence = \sequence\Crop::model()
			->whereStructure($e['structure'])
			->wherePlant($e)
			->option('for-update')
			->exists();

		if(
			$isReloaded === FALSE or
			\series\Cultivation::model()
				->whereStructure($e['structure'])
				->wherePlant($e)
				->option('for-update')
				->exists() or
			Variety::model()
				->wherePlant($e)
				->option('for-update')
				->exists() or
			\series\Task::model()
				->whereStructure($e['structure'])
				->wherePlant($e)
				->option('for-update')
				->exists() or
			self::isUsed($e)
		) {
			Plant::model()->commit();
			Plant::fail('deleteUsed');
			return;
		}

		if($isUsedInSequence) {
			Plant::model()->commit();
			Plant::fail($e['structure']->acceptSequence() ? 'deleteUsedSequence' : 'deleteUsedSequenceDisabled');
			return;
		}

		$cCompositionSpecies = \toolbox\CompositionSpeciesLib::getByPlant($e);

		// Une espèce du plan qui cite le référentiel retient la suppression, et reste au plan sinon
		foreach([$cCompositionSpecies, \toolbox\CompositionSpeciesLib::getByPlantReference($e)] as $cCompositionSpeciesUsing) {

			foreach($cCompositionSpeciesUsing as $eCompositionSpecies) {

				if(\toolbox\CompositionSpeciesLib::isDeletable($eCompositionSpecies) === FALSE) {
					Plant::model()->commit();
					Plant::fail('deleteComposition');
					return;
				}

			}

		}

		foreach($cCompositionSpecies as $eCompositionSpecies) {
			\toolbox\CompositionSpeciesLib::delete($eCompositionSpecies);
		}

		Variety::model()
			->whereStructure($e['structure'])
			->wherePlant($e)
			->delete();

		Forecast::model()
			->whereStructure($e['structure'])
			->wherePlant($e)
			->delete();

		\product\Product::model()
			->whereStructure($e['structure'])
			->wherePlant($e)
			->update([
				'plant' => new Plant()
			]);

		Plant::model()->delete($e);

		Plant::model()->commit();

	}

}
?>

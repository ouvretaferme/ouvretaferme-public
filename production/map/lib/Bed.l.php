<?php
namespace map;

class BedLib extends BedCrud {

	/** Dans « Modifier des planches », la saison laissée à chacune quand elles n'ont pas la même. */
	const string SEASON_MIXED = 'mixed';

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['plot', 'name', 'length', 'width', 'alleyWidth'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['plot', 'name', 'length', 'width', 'alleyWidth', 'seasonFirst', 'seasonLast'];
	}

	/**
	 * Les dimensions que « Modifier des planches » change : celles que le formulaire déclare modifiées dans `changed`. Un champ
	 * laissé tel qu'il s'est ouvert garde la valeur de chaque planche, ce qui permet de changer la seule longueur de planches de
	 * largeurs différentes. Vider le passe-pied le retire, puisqu'une planche peut ne pas en avoir ; une longueur ou une largeur
	 * vidée ne change rien, une planche ne pouvant pas s'en passer. Rien de modifié, rien à enregistrer.
	 */
	public static function getPropertiesUpdateSize(array $input): array {

		$properties = array_values(array_filter(['length', 'width', 'alleyWidth'], function(string $property) use($input) {

			if(($input['changed'][$property] ?? NULL) !== '1') {
				return FALSE;
			}

			return ($property === 'alleyWidth' or ($input[$property] ?? '') !== '');

		}));

		if($properties === []) {
			Bed::fail('size.empty');
		}

		return $properties;

	}

	/**
	 * Les saisons que « Modifier des planches » change : celles qui s'écartent de l'ouverture du formulaire. Une saison laissée telle
	 * quelle garde la valeur de chaque planche, et changer le début ne touche pas la fin. Rien de modifié, rien à enregistrer.
	 */
	public static function getPropertiesUpdateSeason(Bed $eBedSeason, array $input): array {

		$eBedSeason->expects(['seasonFirst', 'seasonLast', 'propertiesMixed']);

		$properties = array_values(array_filter(['seasonFirst', 'seasonLast'], function(string $property) use($eBedSeason, $input) {

			$opened = in_array($property, $eBedSeason['propertiesMixed']) ? self::SEASON_MIXED : (string)$eBedSeason[$property];

			return ($input[$property] ?? $opened) !== $opened;

		}));

		if($properties === []) {
			Bed::fail('season.empty');
		}

		return $properties;

	}

	/** Les saisons communes aux planches, qui préremplissent « Modifier des planches » comme les dimensions (`getSizeCommon()`). */
	public static function getSeasonCommon(Plot $ePlot, \Collection $cBed): Bed {

		$ePlot->expects(['structure', 'zone']);

		return self::getCommon($cBed, ['seasonFirst', 'seasonLast'])->merge([
			'plot' => $ePlot,
			'zone' => $ePlot['zone'],
			'structure' => $ePlot['structure']
		]);

	}

	/**
	 * Les dimensions communes aux planches, qui préremplissent « Modifier des planches » : la surface n'est commune que si la
	 * longueur et la largeur le sont.
	 */
	public static function getSizeCommon(\Collection $cBed): Bed {

		$eBed = self::getCommon($cBed, ['length', 'width', 'alleyWidth']);

		$eBed['area'] = ($eBed['length'] !== NULL and $eBed['width'] !== NULL) ? $eBed['length'] * $eBed['width'] / 100 : 0;

		return $eBed;

	}

	/** Les valeurs communes aux planches : celle qui diffère d'une planche à l'autre reste vide et se nomme dans `propertiesMixed`. */
	private static function getCommon(\Collection $cBed, array $properties): Bed {

		$eBed = new Bed([
			'propertiesMixed' => []
		]);

		foreach($properties as $property) {

			// getColumn() saute les valeurs nulles, alors qu'une valeur vide sur une seule planche les distingue des autres
			$values = [];

			foreach($cBed as $eBedSelected) {
				$values[] = $eBedSelected[$property];
			}

			$values = array_unique($values, SORT_REGULAR);

			if(count($values) === 1) {
				$eBed[$property] = $values[array_key_first($values)];
			} else {
				$eBed[$property] = NULL;
				$eBed['propertiesMixed'][] = $property;
			}

		}

		return $eBed;

	}


	/**
	 * $properties : ce que chaque planche lit de son index. Le formulaire des planches ne donne que leurs noms, leurs dimensions
	 * étant communes, alors que les planches d'un jardin neuf ont chacune la longueur que sa forme leur laisse.
	 */
	public static function buildFromInput(Bed $eBedSource, array $input, array $properties = ['name']): \Collection {

		$eBedSource->expects([
			'plot' => ['structure']
		]);

		$cBed = new \Collection();

		$fw = new \FailWatch();

		$names = $input['name'] ?? [];

		if(is_array($names) === FALSE) {
			Bed::fail('names.check');
			return $cBed;
		}

		// Le champ du nombre ne borne que le navigateur, et chaque planche s'insère seule dans la transaction de l'envoi
		if(count($names) > MapSetting::$onboardingBedsMax) {
			Bed::fail('number.check', ['value' => MapSetting::$onboardingBedsMax], wrapper: 'names');
			return $cBed;
		}

		foreach(array_keys($names) as $index) {

			$eBed = clone $eBedSource;
			$eBed->buildIndex($properties, $input, $index, new \PropertyList('create'));

			$cBed[$index] = $eBed;

		}

		if($cBed->empty()) {
			Bed::fail('names.check');
			return $cBed;
		}

		// Seule règle que build() ne peut pas porter : il ne voit qu'une planche à la fois
		if($fw->ok()) {

			$names = $cBed->getColumn('name');

			if(count(array_unique($names)) < count($names)) {
				Bed::fail('names.different');
			}

		}

		return $cBed;

	}

	/**
	 * Le rang de planches à créer dessiné sur la carte d'un jardin qui a sa forme. Les planches n'ont pas encore d'id : la place de
	 * chacune, son coin et son angle, part sous sa position dans le rang, dans un seul champ en JSON dont `$wrapper` est le nom et
	 * reçoit les refus. Rend le rang et la place de chaque planche, vides quand le jardin ne reçoit pas de rang ou que le JSON ne se lit pas.
	 */
	public static function buildDraw(Plot $ePlot, int $season, \Collection $cBed, string $json, string $wrapper): array {

		if($ePlot->canBedLine() === FALSE) {
			Bed::fail('canNotDraw', wrapper: $wrapper);
			return [new Draw(), new \Collection()];
		}

		$input = json_decode($json, TRUE);

		if(is_array($input) === FALSE) {
			Bed::fail('draw.invalid', wrapper: $wrapper);
			return [new Draw(), new \Collection()];
		}

		$eDraw = new Draw([
			'structure' => $ePlot['structure'],
			'plot' => $ePlot
		]);

		$eDraw->build(['season'], [
			'season' => $season
		]);

		$cDraw = new \Collection();

		// Les refus d'une planche se posent sur le champ du rang, qui est le seul que l'écran montre
		foreach($cBed as $position => $eBed) {

			$eDrawBed = new Draw([
				'bed' => $eBed
			]);

			$l = new \PropertyList()->setWrapper(fn() => $wrapper);

			$eDrawBed->build(['corner', 'angle'], [
				'corner' => $input['corner'][$position] ?? NULL,
				'angle' => $input['angle'][$position] ?? NULL
			], $l);

			$cDraw[$position] = $eDrawBed;

			// Les planches d'un rang se postent ensemble : au premier refus, un message suffit
			if($l->getInvalid() !== []) {
				break;
			}

		}

		return [$eDraw, $cDraw];

	}

	public static function buildIds(Plot $ePlot, array $ids): \Collection {

		$ePlot->expects('id');

		if($ids === []) {
			Bed::fail('ids.check');
			return new \Collection();
		}

		$cBed = new \Collection();

		foreach($ids as $id) {

			Bed::model()->cast('id', $id);

			if(Bed::model()->check('id', $id)) {

				$eBed = new Bed([
					'id' => $id
				]);

				$cBed[] = $eBed;

			} else {
				Bed::fail('ids.check');
				return new \Collection();
			}

		}

		if($cBed->empty()) {
			Bed::fail('ids.check');
		}

		// On vérifie que toutes les planches appartiennent bien au jardin, et qu'aucune n'est la planche de remplissage d'un jardin ou
		// d'une parcelle : elle n'a pas de dimensions, et aucune liste ne la propose
		Bed::model()
			->select(['structure', 'plot', 'name', 'length', 'width', 'alleyWidth', 'seasonFirst', 'seasonLast'])
			->whereStatus(Bed::ACTIVE)
			->whereZoneFill(FALSE)
			->wherePlotFill(FALSE)
			->get($cBed);

		if(Bed::model()->found() !== $cBed->count()) {
			Bed::fail('ids.check');
		} else {

			foreach($cBed as $eBed) {

				if($eBed['plot']->is($ePlot) === FALSE) {
					Bed::fail('ids.check');
				}

			}

		}

		return $cBed;

	}

	public static function getByStructure(\structure\Structure $eStructure, int $season): \Collection {

		SeasonLib::whereSeason(Bed::model(), $season);

		$cPlot = PlotLib::getByStructure($eStructure, season: $season);

		return Bed::model()
			->select(Bed::getSelection())
			->whereStructure($eStructure)
			->where('plot', 'IN', $cPlot)
			->where('plotFill', FALSE)
			->where('zoneFill', FALSE)
			->whereStatus(Bed::ACTIVE)
			->getCollection(index: 'id')
			->sort('name');

	}

	public static function getByPlot(Plot $ePlot, int $season): \Collection {

		SeasonLib::whereSeason(Bed::model(), $season);

		return Bed::model()
			->select(['id', 'name'])
			->wherePlot($ePlot)
			->wherePlotFill(FALSE)
			->whereStatus(Bed::ACTIVE)
			->getCollection(index: 'id')
			->sort('name', natural: TRUE);

	}

	/**
	 * La planche que cette première ou cette dernière saison de la parcelle ou du jardin laisserait hors d'eux, comme
	 * PlotLib::getOutside(). Celle qui remplit son jardin ne compte pas, elle en suit les saisons.
	 */
	public static function getOutside(Zone|Plot $eElementParent, string $property, int $season): Bed {

		return SeasonLib::whereOutside(Bed::model(), $property, $season, $eElementParent['seasonFirst'])
			->select(['id', 'name', 'seasonFirst', 'seasonLast', 'plot' => ['name', 'mode', 'zoneFill']])
			->whereZone($eElementParent, if: $eElementParent instanceof Zone)
			->wherePlot($eElementParent, if: $eElementParent instanceof Plot)
			->wherePlotFill(FALSE)
			->whereStatus(Bed::ACTIVE)
			->get();

	}

	/**
	 * Devine la suite de la numérotation à partir des planches en place : le motif
	 * préfixe + nombre + suffixe le plus fréquent, et le nombre qui suit le plus grand.
	 * Sans planche ou sans motif reconnaissable, on repart de 1.
	 */
	public static function guessNumbering(\Collection $cBed): array {

		$patterns = [];

		foreach($cBed as $eBed) {

			if(preg_match('/^(.*?)(\d+)([^\d]*)$/', $eBed['name'], $matches) === 1) {

				$key = $matches[1].'|'.$matches[3];

				$patterns[$key] ??= ['prefix' => $matches[1], 'suffix' => $matches[3], 'max' => 0, 'count' => 0, 'pad' => 0];
				$patterns[$key]['count']++;
				$patterns[$key]['max'] = max($patterns[$key]['max'], (int)$matches[2]);
				$padded = (strlen($matches[2]) > 1 and $matches[2][0] === '0');
				$patterns[$key]['pad'] = max($patterns[$key]['pad'], $padded ? strlen($matches[2]) : 0);

			}

		}

		if($patterns === []) {
			return ['prefix' => '', 'start' => 1, 'suffix' => '', 'pad' => 0];
		}

		uasort($patterns, fn($a, $b) => $b['count'] <=> $a['count']);
		$pattern = first($patterns);

		return ['prefix' => $pattern['prefix'], 'start' => $pattern['max'] + 1, 'suffix' => $pattern['suffix'], 'pad' => $pattern['pad']];

	}

	public static function countWidthsByStructure(\structure\Structure $eStructure, int $season): int {

		SeasonLib::whereSeason(Bed::model(), $season);

		return Bed::model()
			->whereStructure($eStructure)
			->wherePlotFill(FALSE)
			->whereZoneFill(FALSE)
			->getValue(new \Sql('COUNT(DISTINCT width)', 'int'));

	}

	// Une planche à la fois : seule une insertion unitaire rend son id à l'élément, que le trait d'un rang créé avec elles cite
	public static function createCollection(\Collection $c): void {

		Bed::model()->beginTransaction();

		foreach($c as $e) {
			self::create($e);
		}

		Bed::model()->commit();

	}

	// Des planches créées en dessinant leur rang : elles et leur place, ou rien. Une place cite sa planche par son id, connu après sa création
	public static function createCollectionDrawn(\Collection $c, Draw $eDraw, \Collection $cDraw): void {

		Bed::model()->beginTransaction();

		self::createCollection($c);

		DrawLib::createByBeds($eDraw, $cDraw);

		Bed::model()->commit();

	}

	public static function create(Bed $e): void {

		self::prepareCreate($e);

		Bed::model()->insert($e);

	}

	private static function prepareCreate(Bed $e): void {

		$e->expects([
			'plot' => ['structure', 'zone'],
		]);

		$e['zone'] = $e['plot']['zone'];
		$e['structure'] = $e['plot']['structure'];

		$e->add([
			'seasonFirst' => NULL,
			'seasonLast' => NULL
		]);

		SeasonLib::bound($e, self::getPlotSeasons($e['plot']));

	}

	// Relues en base quand le jardin de l'appelant ne les porte pas : celui qui vient d'être créé les porte déjà en base
	private static function getPlotSeasons(Plot $ePlot): Plot {

		if($ePlot->offsetExists('seasonFirst') and $ePlot->offsetExists('seasonLast')) {
			return $ePlot;
		}

		return Plot::model()
			->select(['seasonFirst', 'seasonLast'])
			->whereId($ePlot)
			->get();

	}

	// Après un changement de jardin ou de saisons, chaque planche reprend les bornes de son jardin
	private static function boundToPlot(\Collection $c): void {

		$cBed = Bed::model()
			->select(['id', 'seasonFirst', 'seasonLast', 'plot' => ['seasonFirst', 'seasonLast']])
			->whereId('IN', $c)
			->getCollection();

		foreach($cBed as $eBed) {

			$values = SeasonLib::bound($eBed, $eBed['plot']);

			if($values !== []) {
				Bed::model()->update($eBed, $values);
			}

		}

	}

	/**
	 * Une planche qui change de jardin garde au moins une saison dans le nouveau, sans quoi elle ne serait plus sur aucun plan. Jugé
	 * ici, où passent « Déplacer » et l'API, qui peuvent n'envoyer que le jardin. Des saisons envoyées avec lui remplacent celles de
	 * la planche, et Bed::properties() les a jugées.
	 */
	private static function acceptPlot(\Collection $c, \Element $e, array $properties): bool {

		if(
			in_array('plot', $properties) === FALSE or
			array_intersect(['seasonFirst', 'seasonLast'], $properties) !== []
		) {
			return TRUE;
		}

		$ePlot = self::getPlotSeasons($e['plot']);

		foreach(['seasonFirst', 'seasonLast'] as $property) {

			if($ePlot[$property] === NULL) {
				continue;
			}

			$eBed = SeasonLib::whereOutside(Bed::model(), $property, $ePlot[$property], NULL)
				->select(['name', 'seasonFirst', 'seasonLast'])
				->whereId('IN', $c)
				->wherePlot('!=', $e['plot'])
				->get();

			if($eBed->notEmpty()) {
				Bed::fail('plot.'.$property, ['eBed' => $eBed]);
				return FALSE;
			}

		}

		return TRUE;

	}

	public static function updatePlotCollection(\Collection $c, Bed $e): void {

		$e->expects(['plot']);

		$names = array_filter($c->getColumn('name'), fn($name) => $name !== NULL);

		if(
			$names !== [] and
			Bed::model()
				->wherePlot($e['plot'])
				->whereName('IN', $names)
				->whereStatus(Bed::ACTIVE)
				->whereId('NOT IN', $c)
				->exists()
		) {
			Bed::fail('plot.duplicate');
			return;
		}

		self::updateCollection($c, $e, ['plot']);

	}

	/**
	 * La saison changée se juge avec l'autre saison de chaque planche, qui peut différer de l'une à l'autre : une planche qui
	 * finirait avant de commencer ne serait plus sur aucun plan.
	 */
	public static function updateSeasonCollection(\Collection $c, Bed $e, array $properties): void {

		foreach($c as $eBed) {

			$seasonFirst = in_array('seasonFirst', $properties) ? $e['seasonFirst'] : $eBed['seasonFirst'];
			$seasonLast = in_array('seasonLast', $properties) ? $e['seasonLast'] : $eBed['seasonLast'];

			if(
				$seasonFirst !== NULL and
				$seasonLast !== NULL and
				$seasonFirst > $seasonLast
			) {
				Bed::fail(in_array('seasonFirst', $properties) ? 'seasonFirst.bed' : 'seasonLast.bed', ['eBed' => $eBed]);
				return;
			}

		}

		self::updateCollection($c, $e, $properties);

	}

	public static function updateCollection(\Collection $c, \Element $e, array $properties): void {

		if(self::acceptPlot($c, $e, $properties) === FALSE) {
			return;
		}

		self::prepareUpdate($e, $properties);

		Bed::model()->beginTransaction();

		parent::updateCollection($c, $e, $properties);

		if(array_intersect(['plot', 'seasonFirst', 'seasonLast'], $properties) !== []) {
			self::boundToPlot($c);
		}

		if(in_array('plot', $properties)) {

			\series\Place::model()
				->whereStructure($e['structure'])
				->whereBed('IN', $c)
				->update([
					'plot' => $e['plot'],
					'zone' => $e['zone']
				]);

			DrawLib::deleteByBedsOutsidePlot($c, $e['plot']);

		}

		Bed::model()->commit();

	}

	public static function update(Bed $e, array $properties = []): void {

		if(self::acceptPlot(new \Collection([$e]), $e, $properties) === FALSE) {
			return;
		}

		self::prepareUpdate($e, $properties);

		Bed::model()->beginTransaction();

		parent::update($e, $properties);

		if(array_intersect(['plot', 'seasonFirst', 'seasonLast'], $properties) !== []) {
			self::boundToPlot(new \Collection([$e]));
		}

		if(in_array('plot', $properties)) {

			\series\Place::model()
				->whereStructure($e['structure'])
				->whereBed($e)
				->update([
					'plot' => $e['plot'],
					'zone' => $e['zone']
				]);

			DrawLib::deleteByBedsOutsidePlot(new \Collection([$e]), $e['plot']);

		}

		Bed::model()->commit();

	}

	private static function prepareUpdate(\Element $e, array &$properties) {

		$e['updatedAt'] = new \Sql('NOW()');
		$properties[] = 'updatedAt';

		// La surface se calcule sur chaque ligne, avec ses propres dimensions : une collection dont on ne change que la longueur garde
		// les largeurs de chaque planche. MySQL écrit les colonnes de gauche à droite, et la surface vient après les dimensions
		if(in_array('length', $properties) or in_array('width', $properties)) {

			$e['area'] = new \Sql('length * width / 100');
			$properties[] = 'area';

		}

		if(in_array('plot', $properties)) {

			$e->expects(['plot' => ['zone']]);

			$e['zone'] = $e['plot']['zone'];
			$properties[] = 'zone';

		}

	}

	public static function deleteCollection(\Collection $c): void {

		foreach($c as $e) {
			self::delete($e);
		}

	}

	public static function delete(Bed $e): void {

		$e->expects(['id', 'structure']);

		// L'usage se lit en lecture verrouillante dans la transaction qui supprime : une série posée entre la lecture
		// et l'écriture garderait sa place sur une planche effacée, et une lecture simple rendrait l'instantané de la transaction de
		// l'appelant (décidé le 2026-12-18)
		Bed::model()->beginTransaction();

		if(Bed::model()->reloadForUpdate($e, ['structure']) === FALSE) {
			Bed::model()->commit();
			return;
		}

		if(\series\Place::model()
				->whereStructure($e['structure'])
				->whereBed($e)
				->option('for-update')
				->exists()) {

			Bed::model()->update($e, [
				'status' => Bed::DELETED
			]);

		} else {

			DrawLib::deleteByBed($e);

			Bed::model()
				->wherePlotFill(FALSE)
				->delete($e);

		}

		Bed::model()->commit();

	}

	public static function putFamilyReturns(\Collection $cZone, int $season, int $years, array $rotationExclude): void {

		foreach($cZone as $eZone) {

			foreach($eZone['cPlot'] as $ePlot) {

				foreach($ePlot['cBed'] as $eBed) {
					$eBed['familyReturns'] = self::getFamilyReturns($eBed['cPlace'], $season, $years, $rotationExclude);
				}

			}

		}

	}

	/**
	 * La culture que porte une série, celle que l'alerte de rotation compare : les saisons d'une pérenne sont des
	 * séries distinctes reliées par la première d'entre elles (`perennialFirst`), qui désigne toute la culture, et une
	 * annuelle n'a que la sienne.
	 */
	public static function getCulture(\series\Series $eSeries): int {

		$eSeries->expects(['id', 'cycle', 'perennialFirst']);

		if(
			$eSeries['cycle'] === \series\Series::PERENNIAL and
			$eSeries['perennialFirst']->notEmpty()
		) {
			return $eSeries['perennialFirst']['id'];
		} else {
			return $eSeries['id'];
		}

	}

	/**
	 * Les saisons où une culture arrive sur une planche. Une culture déjà présente la saison précédente, une pérenne
	 * restée en place, n'y arrive pas : elle ne compte qu'une fois, la saison où elle a été posée.
	 *
	 * @param array<int, array<int, true>> $cultures saison => culture => TRUE
	 * @return int[]
	 */
	public static function getArrivals(array $cultures): array {

		$arrivals = [];

		foreach($cultures as $season => $list) {

			if(array_diff_key($list, $cultures[$season - 1] ?? []) !== []) {
				$arrivals[] = $season;
			}

		}

		return $arrivals;

	}

	/**
	 * Les familles passées sur une planche, année par année, avec les cultures qui les y ont portées (`getCulture()`).
	 * L'année est celle de l'implantation (`\series\Cultivation::getRotationYear()`) : un ail planté à l'automne pour la
	 * saison suivante compte l'année de sa plantation. Une espèce exclue du suivi des rotations
	 * (`map\Configuration.rotationExclude`) n'y porte pas sa famille, comme à la pose d'une série (`ZoneLib`).
	 * Les séries se chargent sur les saisons du suivi et la suivante : une série de la plus vieille saison implantée
	 * l'année d'avant tombe donc hors de la fenêtre, sans jamais créer d'alerte.
	 *
	 * @param int[] $rotationExclude
	 * @return array<int, array<int, array<int, true>>> année => famille => culture => TRUE
	 */
	public static function getFamiliesByYear(\Collection $cPlace, array $rotationExclude): array {

		$families = [];

		foreach($cPlace as $ePlace) {

			$culture = self::getCulture($ePlace['series']);

			foreach($ePlace['series']['cCultivation'] as $eCultivation) {

				if(
					$eCultivation['plant']['family']->empty() or
					in_array($eCultivation['plant']['id'], $rotationExclude)
				) {
					continue;
				}

				$families[$eCultivation->getRotationYear($ePlace['series'])][$eCultivation['plant']['family']['id']][$culture] = TRUE;

			}

		}

		return $families;

	}

	public static function getFamilyReturns(\Collection $cPlace, int $season, int $years, array $rotationExclude): array {

		return self::getReturnsFromFamilies(self::getFamiliesByYear($cPlace, $rotationExclude), $season, $years);

	}

	/**
	 * Les retours de famille trop rapprochés, année par année. Chaque année
	 * concernée rend son écart le plus court et la liste des familles qui le
	 * provoquent : sans elles, l'alerte désigne la ligne sans dire laquelle des
	 * trois vignettes est en cause.
	 *
	 * Une culture déjà sur la planche la saison précédente, une pérenne restée en
	 * place, n'y revient pas et n'alerte pas. Une culture qui arrive se compare aux
	 * autres cultures de sa famille, jamais à ses propres saisons.
	 *
	 * @param array<int, array<int, array<int, true>>> $families année => famille => culture => TRUE (`getFamiliesByYear()`)
	 * @return array<int, array{gap: int, families: array<int, int>}>
	 */
	public static function getReturnsFromFamilies(array $families, int $season, int $years): array {

		$returns = [];

		for($i = $season; $i > $season - $years; $i--) {

			foreach(($families[$i] ?? []) as $familyId => $cultures) {

				foreach(array_keys($cultures) as $culture) {

					if(isset($families[$i - 1][$familyId][$culture])) {
						continue;
					}

					for($gap = 1; $gap < $years; $gap++) {

						if(array_diff_key($families[$i - $gap][$familyId] ?? [], [$culture => TRUE]) !== []) {

							$returns[$i] ??= ['gap' => $gap, 'families' => []];
							$returns[$i]['gap'] = min($returns[$i]['gap'], $gap);
							$returns[$i]['families'][$familyId] = min($returns[$i]['families'][$familyId] ?? $gap, $gap);

							break;

						}

					}

				}

			}

		}

		return $returns;

	}

	public static function swapSeries(int $season, Bed $e1, Bed $e2): void {

		$tmp = 999999999 + $e1['id'];

		\series\Place::model()->beginTransaction();

		// L'échange emporte tous les emplacements des deux planches, et l'assolement d'une série clôturée ne se modifie
		// plus (décidé le 2026-12-17). La garde vit ici, seul écrivain de l'échange, que deux routes appellent
		// (`series/place:doSwapBed`, `map/bed:doSwapSeries`), et se lit sous verrou : une clôture concurrente attend
		$closed = \series\Place::model()
			->join(\series\Series::model(), 'm1.series = m2.id')
			->where('m1.structure', $e1['structure'])
			->where('m1.season', $season)
			->where('m1.bed', 'IN', [$e1['id'], $e2['id']])
			->where('m2.status', \series\Series::CLOSED)
			->option('for-update')
			->exists();

		if($closed) {

			// Rien n'est écrit : la transaction se ferme sans rollBack(), qui viderait aussi celle de l'appelant
			\series\Place::model()->commit();

			\Fail::log('series\Series::closed');
			return;

		}

		// Une planche supprimée sort du plan (`PlotLib`, planches actives) : les séries qu'elle recevrait ne se
		// reprendraient plus par l'écran. Le statut se lit sous verrou, comme `delete()` le pose
		$cBedActive = Bed::model()
			->select(['id', 'name', 'length', 'width', 'area'])
			->whereId('IN', [$e1['id'], $e2['id']])
			->whereStructure($e1['structure'])
			->whereStatus(Bed::ACTIVE)
			->option('for-update')
			->getCollection(index: 'id');

		if($cBedActive->count() !== 2) {

			\series\Place::model()->commit();

			\Fail::log('series\Place::bedsCheck');
			return;

		}

		// Une série en planches garde sa longueur et prend la largeur de la planche qu'elle reçoit, une série en surface
		// libre garde sa surface. L'échange respecte donc les bornes que `PlaceLib::buildFromBeds()` pose au choix des
		// planches : au-delà, le plan compterait plus que la planche ne porte
		$cPlace = \series\Place::model()
			->select([
				'id', 'bed', 'length', 'width', 'area',
				'series' => ['name', 'use', 'alleyWidth', 'area']
			])
			->whereStructure($e1['structure'])
			->whereSeason($season)
			->whereBed('IN', [$e1['id'], $e2['id']])
			->whereSeries('!=', NULL)
			->getCollection();

		$cPlaceResized = new \Collection();
		$cSeriesResized = new \Collection();

		// La surface que l'échange donne à chaque série, dont une peut occuper les deux planches
		$areas = [];

		foreach($cPlace as $ePlace) {

			$eBedTarget = $cBedActive[$ePlace['bed']->is($e1) ? $e2['id'] : $e1['id']];

			$isExceeded = match($ePlace['series']['use']) {
				\series\Series::BED => ($eBedTarget['length'] !== NULL and $ePlace['length'] > $eBedTarget['length']),
				\series\Series::BLOCK => ($eBedTarget['area'] !== NULL and $ePlace['area'] > $eBedTarget['area'])
			};

			if($isExceeded) {

				\series\Place::model()->commit();

				\Fail::log('series\Place::bedsSwap', [$ePlace['series'], $eBedTarget]);
				return;

			}

			$eSeries = $ePlace['series'];

			if(
				$eSeries['use'] === \series\Series::BED and
				$eBedTarget['width'] !== NULL and
				$ePlace['width'] !== $eBedTarget['width']
			) {

				$areas[$eSeries['id']] ??= $eSeries['area'];
				$areas[$eSeries['id']] += $ePlace['length'] * ($eBedTarget['width'] - $ePlace['width']) / 100;

				$ePlace['width'] = $eBedTarget['width'];

				$cPlaceResized[] = $ePlace;
				$cSeriesResized[$eSeries['id']] = $eSeries;

			}

		}

		if($areas !== [] and max($areas) > \series\Series::getAreaMax()) {

			\series\Place::model()->commit();

			\Fail::log('series\Place::areaTotal');
			return;

		}

		$affectedTmp = \series\Place::model()
			->whereStructure($e1['structure'])
			->whereSeason($season)
			->whereBed($e1)
			->update([
				'bed' => $tmp
			]);

		\series\Place::model()
			->whereStructure($e1['structure'])
			->whereSeason($season)
			->whereBed($e2)
			->update([
				'bed' => $e1,
				'plot' => $e1['plot'],
				'zone' => $e1['zone']
			]);

		if($affectedTmp > 0) {

			\series\Place::model()
				->whereStructure($e1['structure'])
				->whereSeason($season)
				->whereBed($tmp)
				->update([
					'bed' => $e2,
					'plot' => $e2['plot'],
					'zone' => $e2['zone']
				]);

		}

		foreach($cPlaceResized as $ePlace) {
			\series\PlaceLib::update($ePlace, ['width']);
		}

		foreach($cSeriesResized as $eSeries) {
			\series\PlaceLib::recalculateAreaBySeries($eSeries);
		}

		\series\Place::model()->commit();

	}

}
?>

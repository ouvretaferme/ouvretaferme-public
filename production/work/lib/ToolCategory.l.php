<?php
namespace work;

class ToolCategoryLib extends ToolCategoryCrud {

	use \util\PositionLib;

	/** Les catégories de toute structure, par leur code. */
	const COMMON = ['engin', 'outil-attele', 'pulverisateur', 'outil-main'];

	/** Les catégories que chaque atelier ajoute aux communes, par le `fqn` de l'atelier. */
	const PRODUCTIONS = [
		'maraichage' => ['bache', 'voile', 'palissage', 'plateau', 'semis', 'irrigation', 'recolte'],
		'legume' => ['bache', 'voile', 'semis', 'irrigation', 'recolte'],
		'arboriculture' => ['voile', 'palissage', 'irrigation', 'taille', 'recolte'],
		'petit-fruit' => ['bache', 'voile', 'palissage', 'irrigation', 'taille', 'recolte'],
		'grande-culture' => ['semis', 'grain'],
		'vigne' => ['palissage', 'taille', 'vendange', 'cuverie'],
		'fleur' => ['bache', 'voile', 'palissage', 'plateau', 'irrigation', 'recolte'],
		'semence' => ['bache', 'voile', 'plateau', 'irrigation', 'recolte'],
		'horticulture' => ['bache', 'voile', 'plateau', 'irrigation'],
		'ppam' => ['bache', 'plateau', 'irrigation', 'recolte', 'sechage'],
		'champignon' => ['irrigation', 'recolte'],
		'bovin' => ['cloture', 'mangeoire', 'contention', 'traite'],
		'caprin' => ['cloture', 'mangeoire', 'contention', 'traite'],
		'ovin' => ['cloture', 'mangeoire', 'contention', 'traite'],
		'equin' => ['cloture', 'mangeoire', 'contention'],
		'porcin' => ['abri', 'cloture', 'mangeoire', 'contention'],
		'volaille' => ['abri', 'cloture', 'mangeoire'],
		'cuniculture' => ['abri', 'mangeoire'],
		'heliciculture' => ['cloture', 'mangeoire'],
		'apiculture' => ['ruche', 'hausse', 'miel', 'tenue'],
		'boulangerie' => ['cuisson', 'froid'],
		'cosmetique' => ['cuisson', 'froid'],
		'restauration' => ['cuisson', 'froid'],
		'brasserie' => ['cuverie', 'froid'],
		'conserverie' => ['cuisson', 'froid', 'bocal'],
		'transformation' => ['cuisson', 'froid', 'bocal'],
		'other' => [],
	];

	/**
	 * Les débuts de mots qui rangent un matériel d'après son nom, lu sans accents ni majuscules. Le premier reconnu dans le
	 * nom l'emporte, là où se tient ce que le matériel est : une fourche à foin est un outil à main, une caisse à abricots
	 * une caisse. Au même endroit du nom, c'est la première ligne d'ici, d'où leur ordre : un filet électrique est une
	 * clôture et un filet à ramer un palissage avant d'être un filet, un film 500 trous est un voile avant d'être un film.
	 *
	 * Un nom mal rangé se corrige sur la fiche du matériel. La règle ne change que pour un nom que plusieurs structures
	 * emploient, avec sa ligne dans `ToolCategoryTest::testNameSorts()`.
	 */
	const NAMES = [
		['ruche', 'ruche'],
		['miel', 'extracteur(?! (a jus|d |de (jus|fumee|vapeur)))|maturateur|desoperculat'],
		['hausse', 'hausse|cadres?$|cadres? (de (corps|hausse|ruche)|dadant|langstroth|warre|cire)'],
		['tenue', 'vareuse|enfumoir'],
		['abri', 'poulailler|clapier|abris?( mobiles?)?( (a|pour|des?))? (porc|cochon|truie|volaille|poule|mouton|brebis|chevre|vache|cheva|lapin|animaux)'],
		['mangeoire', 'mangeoire|abreuvoir|ratelier|nourrisseur'],
		['contention', 'contention|cornadis|pese betail|pesee'],
		['traite', 'traite\b|trayeuse|tanks?( a lait|$)'],
		['taille', 'greffoir|ebranchoir|echenilloir'],
		['vendange', 'vendange'],
		['cuverie', 'cuverie|barrique|pressoir|fermenteur'],
		['froid', 'chambres? froide|cellules? (de refroidissement|frigo)|frigo|refrigerateur|congelateur'],
		['grain', 'cellule|silo\b(?!.?sac)|vis a grain'],
		['sechage', 'sechoir|claie'],
		['cuisson', 'four\b|marmite|autoclave|plaques? (de cuisson|a induction)'],
		['bocal', 'bocal|bocaux|sertisseuse|doseuse'],
		['cloture', 'cloture|electrificateur|filets? (electri|de cloture|(a )?(mouton|volaille|poule|brebis|chevre))|piquets? (de cloture|electrique)'],
		['palissage', 'filets? (a (ramer|palisser)|treillis|palissage|de palissage)|treillis|tuteur|ficelle|clip|piquet|fers? a beton|roller|palissage'],
		['bache', 'bache(?!use)|toile|paillage|kraft|papier|occult|solaris|mulch|silo.?sac|biofilm|opalin|paille(?!use)|foin|sciure|tt\b'],
		['voile', 'filet|voile|p ?(17|19|30|60)\b|arceau|tunnel|filclimat|filbio|anti.?insecte|(film )?500 trous'],
		['bache', 'film'],
		['semis', 'semoir|planteuse|repiqueuse|plantoir|cadres? (de semis|a (semer|planter|repiquer))'],
		['outil-attele', '(g[iy]ro)?broyeur|herse|houe rotative|cultivateur|cultirateau|cultibutte|vibroculteur|vibroplanche|vibro\b(?! [a-z])|canadien|charrue|rotavator|rotovator|rotobeche|rota\b|fraises? rotative|^fraise$|sous soleuse|decompacteur|actisol|enfouisseur|dechaumeu|cover crop|butteu|buteuse|buttoir|kassine|bineuse|faucheuse(?! bcs)|epandeur|remorque|ben+ette|bacheuse|pailleuse|derouleuse|plateau (fourrager|tracteur|de transport)|fourches? a palette|godets? ((a|de) )?(terre\b|chargeur)'],
		['pulverisateur', 'pulveris|pulve\b|atomiseur|(cuve|lance|pompe|rampe)s? de (traitement|desherbage|pulverisation)'],
		['engin', 'tracteur|enjambeur|motoculteur|microculteur|motobineuse|motofaucheuse|camion|fourgon|utilitaire|quad\b|tondeuse(?!s? a (mouton|brebis|chevre))|debr|rotofil|tronconneuse|bcs\b(?! [a-z])|bcs faucheuse|mini.?pelle|pelleteuse|tractopelle|pelle (mecanique|retro|hydraulique|sur chenille)'],
		['plateau', 'plaque(?!s? (chauffante|vibrante))|plateau(?!x? (a fromage|repas))|godet|terrine|alveole|(pa|qp) ?\d'],
		['irrigation', 'gout+e|gag\b|asper(?!ge)|micro.?asper|rampe|irrig|arros|tuyau|vanne|pompe(?!s? (doseuse|a (lisier|vide|chaleur|carburant|essence)))|tensiometre|sprinkler'],
		['recolte', 'caisse(?!s? (enregistreuse|a outils))|cagette|palox|balance|peseuse|laveuse|essoreuse|epinette(?!.* vendange)'],
		['outil-main', 'grelinette|campagnole|binette|houe|pousse pousse|roue sarcl|sarcl|griffe(?!s? (d )?asperge)|serfouette|rateau|fourche|pelle\b|pioche|beche|secateur|couteau|gouge|croc\b|brouette|marqueur|rayonneur|masse\b|marteau|(desherbeur|bruleur)s? thermique'],
	];

	/** Les mêmes, pour le nom d'une intervention que la structure a créée. */
	const ACTIONS = [
		['bache', 'occultation|paillage'],
		['palissage', 'palis|tuteur'],
		['irrigation', 'irrigation'],
		['recolte', 'conditionnement'],
	];

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name'];
	}

	protected static function getPositionModel(\Element $e): ToolCategoryModel {
		return ToolCategory::model()->whereStructure($e['structure']);
	}

	/**
	 * La ligne de la structure, que prend aussi l'enregistrement d'un matériel rangé (`lockForTool()`). Une série range tout
	 * son matériel dans une transaction : sans ce premier verrou commun, deux séries, ou une série et une suppression,
	 * tiendraient leurs catégories chacune dans son ordre et s'attendraient l'une l'autre. Renommer n'écrit qu'une ligne et
	 * s'en passe.
	 */
	protected static function getPositionLock(\Element $e): \structure\Structure {
		return $e['structure'];
	}

	protected static function getPositionFirst(): int {
		return 1;
	}

	public static function getByStructure(\structure\Structure $eStructure): \Collection {

		return ToolCategory::model()
			->select(ToolCategory::getSelection())
			->whereStructure($eStructure)
			->sort(['position' => SORT_ASC])
			->getCollection();

	}

	/**
	 * Tous les codes du logiciel, dans l'ordre où une structure les reçoit : les communs, puis ceux des ateliers.
	 */
	public static function getFqns(): array {
		return array_values(array_unique(array_merge(self::COMMON, ...array_values(self::PRODUCTIONS))));
	}

	/**
	 * Ajoute à la structure les catégories du logiciel qu'elle n'a pas encore, à la suite des siennes. Une catégorie déjà
	 * là se reconnait à son code, même renommée, et à son nom, sans accents ni majuscules comme le compare l'index de la
	 * table : une catégorie que la structure a créée sous le même nom garde sa place, sans recevoir le code.
	 */
	public static function createMissing(\structure\Structure $eStructure, array $fqns): void {

		ToolCategory::model()->beginTransaction();

		self::lockPositions(new ToolCategory(['structure' => $eStructure]));

		$cToolCategory = ToolCategory::model()
			->select(['fqn', 'name', 'position'])
			->whereStructure($eStructure)
			->option('for-update')
			->getCollection();

		$fqnsExisting = $cToolCategory->getColumn('fqn');
		$namesExisting = array_map(fn(string $name) => toFqn($name), $cToolCategory->getColumn('name'));

		$position = max([0, ...$cToolCategory->getColumn('position')]);

		$cToolCategoryMissing = new \Collection();

		foreach(array_intersect(self::getFqns(), $fqns) as $fqn) {

			$name = ToolCategoryUi::getName($fqn);

			if(
				in_array($fqn, $fqnsExisting, TRUE) or
				in_array(toFqn($name), $namesExisting, TRUE)
			) {
				continue;
			}

			// `build()` est sans objet : le code et le nom viennent du logiciel, sans saisie à valider.
			$cToolCategoryMissing[] = new ToolCategory([
				'structure' => $eStructure,
				'fqn' => $fqn,
				'name' => $name,
				'position' => ++$position,
			]);

		}

		if($cToolCategoryMissing->notEmpty()) {
			ToolCategory::model()->insert($cToolCategoryMissing);
		}

		ToolCategory::model()->commit();

	}

	/**
	 * Le code de la catégorie d'un matériel, d'après sa routine, puis son nom, puis son intervention, ou NULL quand aucun
	 * des trois ne la dit. Un produit n'a pas de catégorie.
	 */
	public static function guess(Tool $e): ?string {

		$e->expects(['name', 'routineName', 'action']);

		if($e['action']->notEmpty()) {
			$e['action']->expects(['fqn', 'name']);
		}

		if($e->isStandaloneRoutine()) {
			return NULL;
		}

		return match($e['routineName']) {
			'tray' => 'plateau',
			'sprayer' => 'pulverisateur',
			default => self::guessFromWords(self::NAMES, $e['name']) ?? self::guessFromAction($e['action'])
		};

	}

	private static function guessFromAction(Action $eAction): ?string {

		if($eAction->empty()) {
			return NULL;
		}

		return match($eAction['fqn']) {
			ACTION_SEMIS_PEPINIERE => 'plateau',
			ACTION_SEMIS_DIRECT, ACTION_PLANTATION => 'semis',
			ACTION_RECOLTE => 'recolte',
			default => self::guessFromWords(self::ACTIONS, $eAction['name'])
		};

	}

	private static function guessFromWords(array $words, string $name): ?string {

		$name = toFqn($name, ' ');

		$fqnFirst = NULL;
		$offsetFirst = strlen($name);

		foreach($words as [$fqn, $pattern]) {

			if(
				preg_match('/\b('.$pattern.')/', $name, $matches, PREG_OFFSET_CAPTURE) === 1 and
				$matches[0][1] < $offsetFirst
			) {
				$fqnFirst = $fqn;
				$offsetFirst = $matches[0][1];
			}

		}

		return $fqnFirst;

	}

	/**
	 * La catégorie de la structure où ranger un matériel qui n'en a pas reçu, vide quand rien ne la dit ou que la structure
	 * n'a pas cette catégorie : une autre que celle que son nom désigne le rangerait au mauvais endroit.
	 */
	public static function getGuessed(Tool $e): ToolCategory {

		$fqn = self::guess($e);

		if($fqn === NULL) {
			return new ToolCategory();
		}

		return ToolCategory::model()
			->select('id')
			->whereStructure($e['structure'])
			->whereFqn($fqn)
			->get();

	}

	/**
	 * Tient la catégorie d'un matériel le temps de l'enregistrer, dans la transaction de `ToolLib` : `delete()` attend, puis
	 * vide ce matériel avec les autres. Supprimée depuis qu'on l'a choisie, elle laisse le matériel sans catégorie.
	 */
	public static function lockForTool(Tool $e): void {

		$e->expects(['structure', 'category']);

		if($e['category']->empty()) {
			return;
		}

		self::lockPositions(new ToolCategory(['structure' => $e['structure']]));

		if(ToolCategory::model()->lockForUpdate($e['category']) === FALSE) {
			$e['category'] = new ToolCategory();
		}

	}

	public static function create(ToolCategory $e): void {

		ToolCategory::model()->beginTransaction();

		self::lockPositions($e);

		// Une lecture verrouillante, pour le plafond comme pour le rang : l'appelant a pu lire avant dans sa transaction, et
		// `getPositionNext()` compterait alors sans la catégorie qu'une autre requête vient de valider
		$categories = self::getPositionModel($e)
			->option('for-update')
			->count();

		// Rien n'est écrit avant un refus : la transaction se valide, un `rollBack()` défaisant toute la pile de l'appelant
		if($categories >= WorkSetting::TOOL_CATEGORIES_LIMIT) {

			ToolCategory::model()->commit();

			ToolCategory::fail('limitReached');

			return;

		}

		$e['position'] = self::getPositionFirst() + $categories;

		try {
			parent::create($e);
		} catch(\DuplicateException) {

			ToolCategory::model()->commit();

			ToolCategory::fail('name.duplicate');

			return;

		}

		ToolCategory::model()->commit();

	}

	public static function update(ToolCategory $e, array $properties): void {

		try {
			parent::update($e, $properties);
		} catch(\DuplicateException) {
			ToolCategory::fail('name.duplicate');
		}

	}

	public static function incrementPosition(ToolCategory $e, int $increment): void {
		self::swapPosition($e, $increment);
	}

	/**
	 * Le matériel de la catégorie reste, sans catégorie : celui qu'on y range au même moment est vidé avec les autres, ou ne
	 * la trouve plus (`lockForTool()`).
	 */
	public static function delete(ToolCategory $e): void {

		$e->expects(['id', 'structure']);

		ToolCategory::model()->beginTransaction();

		self::lockPositions($e);

		ToolLib::detachCategory($e);

		parent::delete($e);

		self::renumberPositions($e);

		ToolCategory::model()->commit();

	}

}
?>

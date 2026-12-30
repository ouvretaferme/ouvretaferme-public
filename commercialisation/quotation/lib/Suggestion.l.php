<?php
namespace quotation;

/**
 * Calcule les prix d'un mois, par structure et par cotation.
 *
 * C'est le cœur des relevés de prix : ce que le producteur verra prérempli le 1er
 * du mois suivant, et qu'il n'aura qu'à corriger.
 *
 * Trois sources, dans cet ordre, et l'origine est conservée sur chaque prix —
 * un prix constaté et un prix d'intention ne se valent pas, et le producteur doit
 * pouvoir le lire au moment de valider :
 *
 *   1. SALE     — moyenne pondérée par les quantités réellement vendues ;
 *   2. CATALOG  — le tarif de la gamme, quand la structure n'a rien vendu ;
 *   3. FORECAST — le prévisionnel financier, en dernier recours.
 *
 * Mesuré avant de brancher le prévisionnel : son écart médian aux ventes est nul
 * en vente directe, mais de −8 % en professionnel, avec des pointes à −34 %. Il
 * est fiable pour amorcer un prix TTC, approximatif pour un prix HT.
 *
 * Le TTC vaut pour la vente directe, le HT pour le professionnel : les deux sont
 * stockés sur la ligne de vente, il n'y a pas de TVA à reconstituer.
 */
class SuggestionLib extends SuggestionCrud {

	/**
	 * Ce que build() accepte de construire, ici comme depuis l'API.
	 *
	 * `structure` en est absente : elle vient de la session, jamais de l'entrée.
	 * `startsAt`/`endsAt` non plus — la fenêtre de validité est posée par le
	 * module, elle ne se négocie pas depuis l'extérieur.
	 */
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['quotation', 'type', 'price'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['price'];
	}

	/**
	 * Un prix appartient à une ferme ou à une réponse sans compte, jamais aux deux ni
	 * à personne.
	 *
	 * La garde est ici et non dans `properties()` : aucune des deux colonnes n'est
	 * dans `getPropertiesCreate()`, une étape de `build()` ne serait donc jamais
	 * appelée. Elle lève plutôt qu'elle ne pose un fail — aucune entrée ne peut
	 * produire cet état, seul un appelant fautif le peut, et une ligne sans porteur
	 * n'est visible d'aucun des deux index.
	 */
	public static function create(Suggestion $e): void {

		// Les deux défauts sont posés plutôt que lus sous garde : un appelant n'en pose
		// jamais qu'une, et la comparaison lirait sinon une propriété absente.
		$e['structure'] ??= new \structure\Structure();
		$e['response'] ??= new Response();

		if($e['structure']->empty() === $e['response']->empty()) {
			throw new \Exception('A suggestion belongs either to a structure or to a response');
		}

		parent::create($e);

	}

	/**
	 * Conversion d'une unité de produit vers l'unité imposée par la cotation.
	 *
	 * Un producteur peut vendre en « x 500 g » ce que la cotation exige au kilo :
	 * sans conversion, son prix entrerait à la moitié de sa valeur. La famille
	 * donne la compatibilité, le facteur donne la quantité dans l'unité de la
	 * cotation.
	 *
	 * ⚠️ Ne vaut que pour les unités de **poids**. Le nombre qui figure dans une
	 * unité de compte qualifie le contenu, pas un multiple : une botte de dix
	 * radis reste une botte.
	 *
	 * Les unités absentes (pot, bouteille, colis, barquette) ne se ramènent à
	 * aucune unité de cotation : les produits concernés sont écartés du calcul,
	 * pas rattachés de force.
	 */
	const UNITS = [
		'kg' => ['weight', 1.0],
		'gram-100' => ['weight', 0.1],
		'gram-250' => ['weight', 0.25],
		'gram-500' => ['weight', 0.5],
		'one' => ['piece', 1.0],
		'unit' => ['piece', 1.0],
		'bunch' => ['bunch', 1.0],
		'tray' => ['tray', 1.0],
	];

	/**
	 * Les unités que les structures se créent elles-mêmes, reconnues au libellé.
	 *
	 * `product\Unit.fqn` est nullable : une unité créée par une structure n'en a
	 * pas, et aucune table ne peut la rattacher à une unité standard. Le libellé est
	 * le seul point d'accroche. Mesuré : 3 154 produits portent une unité
	 * personnalisée, dont 558 sur « plant » — c'est-à-dire des plants de pépinière,
	 * qui se vendent bel et bien à la pièce.
	 *
	 * Comparé en minuscules et sans espaces de bord, pas plus : une correspondance
	 * approchée rattacherait « plateau x 4kg » à « plateau ».
	 */
	const UNIT_LABELS = [
		'plant' => 'one',
	];

	/**
	 * Correspondance entre l'unité du prévisionnel (KG/UNIT/BUNCH) et les familles.
	 */
	const FORECAST_UNITS = ['kg' => 'weight', 'unit' => 'piece', 'bunch' => 'bunch'];

	/**
	 * ⚠️ Le gramme nu (`gram`) n'est **pas** dans cette table, et c'est le seul
	 * conditionnement de poids à en être absent. Il ne porte aucune quantité : un
	 * tarif saisi au kilo sur un produit « au gramme » ressort à 1 200 000 € le kilo
	 * — cas réel, un ail. Les 100, 250 et 500 g, eux, disent leur poids et se
	 * convertissent sans ambiguïté.
	 *
	 * Ce qu'on accepte en les gardant : un conditionnement se vend plus cher au kilo
	 * qu'un vrac, on y paie l'emballage et le service. Mesuré le 16/08/2026, une
	 * carotte apéro à 2,50 € les 500 g fait 5,00 € le kilo et tire la médiane d'une
	 * ferme de 3,40 € à 4,20 €. C'est un arbitrage assumé, pas un oubli : 969
	 * rattachements chez environ 390 fermes en dépendent, et les écarter revenait à
	 * ignorer une partie réelle du marché.
	 *
	 * Les bornes de plausibilité ci-dessous ne rattrapent pas ce cas : 5,00 € le kilo
	 * de carotte est parfaitement plausible, il est seulement plus cher.
	 *
	 * Bornes de plausibilité d'un prix, dans l'unité de la cotation.
	 *
	 * Ce n'est pas la borne du schéma — celle-là laisse passer 999 999 € et ne
	 * protège de rien. Elle sert à écarter les incohérences de saisie que la
	 * conversion d'unité amplifie : un produit dont l'unité est le gramme mais
	 * dont le tarif est au kilo ressort à 1 200 000 €/kg, et faisait tomber
	 * l'insertion. Les prix écartés sont comptés et rendus, jamais tus.
	 */
	const MIN_PRICE = QuotationSetting::MIN_PRICE;
	const MAX_PRICE = QuotationSetting::MAX_PRICE;

	/**
	 * La date jusqu'à laquelle un prix saisi aujourd'hui reste valable.
	 */
	public static function getValidUntil(?string $from = NULL): string {
		return \Clock::now()->modify($from ?? 'today')->modify('+'.QuotationSetting::VALIDITY_MONTHS.' month')->format('Y-m-d');
	}

	/**
	 * Les relevés de prix couvrent-ils le pays de cette structure ?
	 *
	 * Sans quoi ses prix n'alimenteraient aucune zone : lui servir le formulaire
	 * reviendrait à lui faire saisir des chiffres qui ne comptent nulle part.
	 */
	public static function isCovered(\structure\Structure $eStructure): bool {
		return (QuotationSetting::getCountry(self::getCountryCode($eStructure)) !== NULL);
	}

	/**
	 * Le code du pays de cette structure, NULL quand elle n'en déclare pas.
	 *
	 * Relu depuis la structure et non depuis l'élément reçu : `StructureLib::getById()`
	 * ne ramène que l'identifiant du pays, et un code absent retomberait sur le défaut
	 * français. Une structure suisse passerait alors pour couverte, une structure belge
	 * verrait les prix de France.
	 */
	public static function getCountryCode(\structure\Structure $eStructure): ?string {

		$eStructureCountry = \structure\Structure::model()
			->select(['legalCountry' => ['id', 'code']])
			->whereId($eStructure)
			->get();

		if($eStructureCountry->empty() or $eStructureCountry['legalCountry']->empty()) {
			return NULL;
		}

		return $eStructureCountry['legalCountry']['code'];

	}

	/**
	 * Les champs d'identité qui manquent aux relevés de prix.
	 *
	 * Le code postal, et lui seul : c'est ce qui décide de la zone — département,
	 * région, pays — et sans lui les prix de la structure n'alimentent aucun
	 * agrégat. Le SIRET n'y a rien à faire : il n'existe qu'en France, il ne sert
	 * à aucun calcul des relevés de prix, et son absence bloquait l'entrée sur une
	 * contrainte qui appartient au module de vente.
	 *
	 * Rend un tableau vide dès qu'il est renseigné : l'étape ne se repose pas, et
	 * aucun marqueur n'est nécessaire pour le savoir — l'absence de la donnée est
	 * la question, sa présence est la réponse.
	 */
	/**
	 * A-t-elle déjà saisi un prix, un jour ?
	 *
	 * Sans fenêtre de validité, à la différence de `SubmissionLib::isContributor()` :
	 * ce qui se demande ici n'est pas « alimente-t-elle en ce moment » mais « a-t-elle
	 * déjà fait la preuve qu'elle produit ». Une structure qui a saisi puis laissé
	 * expirer ses prix ne redevient pas une inconnue.
	 */
	public static function hasDeclared(\structure\Structure $eStructure): bool {

		return Suggestion::model()
			->whereStructure($eStructure)
			->count() > 0;

	}

	public static function getIdentity(\structure\Structure $eStructure): array {

		// Là où l'identité légale ne se règle pas sur place (`StructureSetting::$legalOpen`, le bac à sable), elle est
		// fictive et ne se remplace pas par une vraie : rien ne se demande, et `updateIdentity()`, qui part de cette
		// liste, n'écrit rien.
		if(\structure\StructureSetting::$legalOpen === FALSE) {
			return [];
		}

		$properties = [];

		// Hors de France, le code postal n'apporte rien : `getAreas()` ne rend alors
		// que le pays, sans département ni région, et la zone du lecteur est déjà
		// connue par `legalCountry`. Le demander serait une friction sans contrepartie.
		// En France, un code qui ne désigne aucun département (99999, « [NON-DIFFUSIBLE] »
		// recopié de Sirene) ne situe pas plus les prix qu'un code vide : il se redemande.
		if($eStructure->isFrance() and QuotationSetting::getDepartment($eStructure['legalPostcode'] ?? NULL) === NULL) {
			$properties[] = 'legalPostcode';
		}

		// Le SIRET n'est demandé qu'en France — il n'existe pas ailleurs — et seulement
		// à qui n'a jamais saisi de prix : la porte vise les curieux venus lire les prix
		// des autres, pas les producteurs installés. Il n'ouvre que l'écran, et n'entre
		// dans aucun calcul, aucun agrégat, aucun arrêté.
		if(
			$eStructure->isFrance() and
			($eStructure['siret'] ?? '') === '' and
			self::hasDeclared($eStructure) === FALSE
		) {
			$properties[] = 'siret';
		}

		return $properties;

	}

	public static function updateIdentity(\structure\Structure $eStructure, array $input): void {

		$properties = self::getIdentity($eStructure);

		if($properties === []) {
			return;
		}

		$fw = new \FailWatch();

		if(in_array('legalPostcode', $properties, TRUE)) {
			self::buildPostcode($eStructure, $input);
		}

		if(in_array('siret', $properties, TRUE)) {

			// Écarté avant build(), qui refuserait la chaîne vide sur une colonne à
			// longueur minimale : l'absence se dit par un fail nommé, rattaché au
			// champ, plutôt que par une erreur de format qui parlerait de longueur.
			if(self::isFilled($input, 'siret')) {
				$eStructure->build(['siret'], $input);
			}

			if(($eStructure['siret'] ?? '') === '') {
				\Fail::log('quotation\Suggestion::siretRequired', wrapper: 'siret');
			}

		}

		$fw->validate();

		\structure\StructureLib::update($eStructure, $properties);

	}

	/**
	 * Le code postal d'une ferme en France, qui range ses prix dans une zone.
	 *
	 * Il est nullable au schéma parce que d'autres écrans s'en passent, mais les relevés de prix ne
	 * peuvent rien faire d'une structure sans zone : ses prix n'alimenteraient ni département, ni
	 * région, ni pays. La contrainte est donc posée ici, où elle a un sens, et pas sur la colonne. Il
	 * doit désigner un département : un code qui n'en désigne aucun ne situerait les prix qu'au pays.
	 */
	public static function buildPostcode(\structure\Structure $eStructure, array $input): void {

		// Écarté avant build(), pour la même raison que le SIRET (`updateIdentity()`)
		if(self::isFilled($input, 'legalPostcode') === FALSE) {
			\Fail::log('quotation\Suggestion::postcodeRequired', wrapper: 'legalPostcode');
			return;
		}

		$eStructure->build(['legalPostcode'], $input);

		if(QuotationSetting::getDepartment($eStructure['legalPostcode'] ?? NULL) === NULL) {
			\Fail::log('quotation\Suggestion::postcodeUnknown', wrapper: 'legalPostcode');
		}

	}

	private static function isFilled(array $input, string $property): bool {
		return trim((string)($input[$property] ?? '')) !== '';
	}

	/**
	 * Les filières que la structure a choisi de renseigner, indexées par filière.
	 *
	 * Rend NULL tant qu'elle n'a pas répondu. La distinction ne peut pas venir de la
	 * table : aucune ligne dit aussi bien « pas encore demandé » que « ne suit rien »,
	 * et ne rien suivre est une réponse valable. C'est donc la date de réponse qui fait
	 * foi.
	 */
	public static function getSectors(\structure\Structure $eStructure): ?array {

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		if($eConfiguration['quotationSectorsAt'] === NULL) {
			return NULL;
		}

		return FollowLib::getByStructure($eStructure);

	}

	/**
	 * L'élément de configuration, pour que le formulaire de choix s'y adosse.
	 */
	public static function getConfiguration(\structure\Structure $eStructure): Configuration {
		return ConfigurationLib::readByStructure($eStructure);
	}

	/**
	 * Enregistre les filières que la structure suit, et la date de sa réponse.
	 *
	 * ⚠️ Les filières d'abord : la date dit « a répondu », et l'avancer sur une
	 * réponse refusée ferait taire la question pour une structure qui ne suit toujours
	 * rien, donc à qui l'écran de saisie ne proposerait plus aucun prix.
	 */
	public static function updateSectors(\structure\Structure $eStructure, array $input): void {

		FollowLib::updateByStructure($eStructure, $input);

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['quotationSectorsAt'] = new \Sql('NOW()');

		ConfigurationLib::update($eConfiguration, ['quotationSectorsAt']);

	}

	/**
	 * Les cotations à proposer à une structure, prix compris.
	 *
	 * La liste part du **référentiel** et non des prix déjà calculés : une
	 * structure doit pouvoir renseigner une cotation que le calcul n'a pas su lui
	 * préremplir, faute de produit rattaché ou de vente. Ne montrer que ce qu'on
	 * avait trouvé revenait à lui interdire de nous corriger.
	 *
	 * Le filtre qui subsiste, et qui fait tout l'intérêt du formulaire : les
	 * **secteurs qu'elle a choisis** — on ne demande pas de fruits à un maraîcher.
	 * Le filtre de saison est commandé par QuotationSetting::SEASON_FILTER, levé le
	 * temps du lancement.
	 *
	 * Chaque cotation reçoit ses deux prix props-drillés, un par canal, sous
	 * 'eQuotationSuggestionPrivate' et 'eQuotationSuggestionPro'.
	 */
	/**
	 * Une seule cotation, dans l'état exact où l'écran de saisie la montre : prix,
	 * produits, propositions, suivi. Sert à redessiner sa ligne après un geste qui
	 * ne concerne qu'elle, sans recharger la page.
	 *
	 * Passe par getByStructure() plutôt que par une requête à part : c'est lui qui
	 * pose les propriétés calculées, et une ligne rendue depuis un autre chemin
	 * finirait par différer de ses voisines.
	 */
	public static function getRefreshed(\structure\Structure $eStructure, Quotation $eQuotation): Quotation {

		$cQuotation = self::getByStructure($eStructure);
		TrackingLib::addTracked($cQuotation, $eStructure);

		if($cQuotation->offsetExists($eQuotation['id']) === FALSE) {
			throw new \NotExpectedAction('Cotation introuvable');
		}

		return $cQuotation[$eQuotation['id']];

	}

	/**
	 * Une cotation active lue par son identifiant, parmi le référentiel de Ouvretaferme et les cotations
	 * des groupes que la structure alimente. L'identifiant vient de la requête, et celui d'une cotation
	 * propre à un autre groupe ne doit rien rendre. Les filières suivies ne la bornent pas : c'est
	 * `getProposedById()` qui s'en tient à l'écran de saisie.
	 */
	public static function getActiveById(\structure\Structure $eStructure, int $id): Quotation {

		$select = Quotation::getSelection();
		$select['unit'] = ['id', 'fqn', 'singular'];

		return Quotation::model()
			->select($select)
			->whereId($id)
			->whereStatus(Quotation::ACTIVE)
			->or(
				fn() => $this->whereCommunity(NULL),
				fn() => $this->whereCommunity('IN', SectorLib::getCommunityIds($eStructure))
			)
			->get();

	}

	/**
	 * Une cotation active lue par son identifiant, si l'écran de saisie la propose à la structure (`getByStructure()`) :
	 * les gestes de l'écran redessinent sa ligne après l'écriture (`getRefreshed()`). `getActiveById()` reste plus large
	 * pour le rattachement automatique, qui rattache un produit à sa cotation quelle que soit la filière suivie.
	 */
	public static function getProposedById(\structure\Structure $eStructure, int $id): Quotation {

		$eQuotation = self::getActiveById($eStructure, $id);

		if(
			$eQuotation->notEmpty() and
			self::isProposed($eQuotation, SectorLib::getByStructure($eStructure), self::getSectors($eStructure), (int)\Clock::format('n')) === FALSE
		) {
			return new Quotation();
		}

		return $eQuotation;

	}

	/**
	 * Une cotation ne se demande que dans une filière proposée à la structure, celles de Ouvretaferme et celles des groupes
	 * qu'elle alimente, et parmi elles dans celles qu'elle suit quand elle a répondu.
	 */
	private static function isProposed(Quotation $eQuotation, \Collection $cSectorAvailable, ?array $sectors, int $monthNumber): bool {

		if($cSectorAvailable->offsetExists($eQuotation['sector']['id']) === FALSE) {
			return FALSE;
		}

		if($sectors !== NULL and isset($sectors[$eQuotation['sector']['id']]) === FALSE) {
			return FALSE;
		}

		if(QuotationSetting::SEASON_FILTER and in_array($monthNumber, (array)$eQuotation['seasonMonths'], TRUE) === FALSE) {
			return FALSE;
		}

		return TRUE;

	}

	public static function getByStructure(\structure\Structure $eStructure): \Collection {

		// L'unité est affichée en toutes lettres dans le formulaire : sans cette
		// surcharge, getSelection() n'en rend que l'id. Assignation explicite, car
		// l'opérateur + ne remplace pas une clé déjà présente.
		$select = Quotation::getSelection();
		$select['unit'] = ['id', 'singular', 'short', 'fqn'];
		// Le fqn de l'espèce porte sa vignette, affichée en tête de ligne.
		$select['plant'] = ['id', 'name', 'fqn'];
		// Le nom de la filière titre chaque tableau de la page de saisie.
		$select['sector'] = ['name', 'position', 'community'];

		$cSectorAvailable = SectorLib::getByStructure($eStructure);

		$cQuotationAll = Quotation::model()
			->select($select)
			->whereStatus(Quotation::ACTIVE)
			// Le référentiel de Ouvretaferme, plus les cotations des groupes que la ferme
			// alimente : une cotation de groupe ne se demande qu'à ses fermes.
			->or(
				fn() => $this->whereCommunity(NULL),
				fn() => $this->whereCommunity('IN', SectorLib::getCommunityIds($eStructure))
			)
			->getCollection();

		$cQuotation = new \Collection();
		$monthNumber = (int)\Clock::format('n');
		$sectors = self::getSectors($eStructure);

		foreach($cQuotationAll as $eQuotation) {

			if(self::isProposed($eQuotation, $cSectorAvailable, $sectors, $monthNumber) === FALSE) {
				continue;
			}

			$cQuotation[$eQuotation['id']] = $eQuotation;

		}

		self::fillOpen($eStructure, $cQuotation);

		self::addProducts($cQuotation, $eStructure);
		self::addProposals($cQuotation, $eStructure);
		self::addGuards($cQuotation);
		self::addStates($cQuotation, $eStructure);
		PauseLib::addPaused($cQuotation, $eStructure);

		// Par secteur, puis par espèce, puis par nom. Le tri du référentiel (position,
		// donc effectif décroissant) sert à l'arbitrage, pas à la saisie : un
		// producteur cherche un produit par son nom, pas par sa popularité.
		//
		// L'espèce avant le nom, sans quoi une cotation dont le nom ne commence pas
		// par celui de l'espèce se retrouve à l'autre bout de la liste et le tableau
		// affiche deux fois le même en-tête — la fleur de courgette classée à F, loin
		// de la courgette, paraissait ne pas lui être rattachée.
		return self::sortByPlant($cQuotation);

	}

	/**
	 * Les cotations dont le champ porte déjà un prix, et avant elles celles dont un prix est périmé, qui attendent un geste.
	 * Une cotation en pause n'a pas de champ à remplir et reste dans sa filière.
	 *
	 * Suppose `TrackingLib::addTracked()` déjà passé sur la collection : sous suivi automatique, un prix périmé ne se lit
	 * plus comme tel, le champ porte celui des produits.
	 */
	public static function getKnown(\Collection $cQuotation): \Collection {

		$isTracked = fn(Quotation $eQuotation) => ($eQuotation['tracked'] and $eQuotation['trackable']);

		$isExpired = fn(Quotation $eQuotation) => (
			$isTracked($eQuotation) === FALSE and (
				($eQuotation['statePrivate']['state'] ?? NULL) === 'expired' or
				($eQuotation['statePro']['state'] ?? NULL) === 'expired'
			)
		);

		$cQuotationActive = $cQuotation->find(fn(Quotation $eQuotation) => $eQuotation['paused'] === FALSE);

		$cQuotationFilled = $cQuotationActive->find(fn(Quotation $eQuotation) => (
			$isExpired($eQuotation) === FALSE and (
				$isTracked($eQuotation) or
				$eQuotation['eQuotationSuggestionPrivate']->notEmpty() or
				$eQuotation['eQuotationSuggestionPro']->notEmpty()
			)
		));

		return $cQuotationActive->find($isExpired)->mergeCollection($cQuotationFilled, reindex: FALSE);

	}

	/**
	 * Pose sur chaque cotation d'une grille les prix en cours de la structure, vides quand elle n'en a pas. Un prix
	 * périmé n'est pas repris.
	 */
	public static function fillOpen(\structure\Structure $eStructure, \Collection $cQuotation): void {

		foreach($cQuotation as $eQuotation) {
			$eQuotation['eQuotationSuggestionPrivate'] = new Suggestion();
			$eQuotation['eQuotationSuggestionPro'] = new Suggestion();
		}

		// Le plus récent d'une case doublée, celui que la grille enregistrera.
		foreach(self::getOpenByStructure($eStructure, $cQuotation->getIds()) as $suggestions) {
			$eSuggestion = $suggestions[array_key_last($suggestions)];
			$property = ($eSuggestion['type'] === Suggestion::PRIVATE) ? 'eQuotationSuggestionPrivate' : 'eQuotationSuggestionPro';
			$cQuotation[$eSuggestion['quotation']['id']][$property] = $eSuggestion;
		}

	}

	/**
	 * Les prix ouverts de la structure pour chaque cotation et circuit, indexés `<cotation>_<circuit>`
	 * comme les champs de la grille, du plus ancien au plus récent. Une case n'en porte qu'un, sauf
	 * celles qu'une course d'avant le verrou de la structure a doublées (`closeOlder()`).
	 *
	 * Avec `$withExpired`, les prix périmés que rien n'a clos y sont aussi, et une case peut en porter plusieurs.
	 */
	private static function getOpenByStructure(\structure\Structure $eStructure, array $quotations, bool $withExpired = FALSE): array {

		if($quotations === []) {
			return [];
		}

		$today = \Clock::date();

		$cSuggestion = Suggestion::model()
			->select(['id', 'quotation', 'type', 'price', 'startsAt', 'endsAt', 'updatedAt'])
			->whereStructure($eStructure)
			->whereQuotation('IN', $quotations)
			->whereStartsAt('<=', $today)
			->whereEndsAt('>=', $today, if: $withExpired === FALSE)
			->sort(['startsAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$suggestions = [];

		foreach($cSuggestion as $eSuggestion) {

			if(self::isClosedByCorrection($eSuggestion)) {
				continue;
			}

			$suggestions[$eSuggestion['quotation']['id'].'_'.$eSuggestion['type']][] = $eSuggestion;

		}

		return $suggestions;

	}

	/**
	 * Parmi des cotations au prix périmé, celles dont le champ le montrait : sous suivi automatique, il porte le prix des
	 * produits, et l'effacer ne dit rien du prix périmé.
	 *
	 * @param Quotation[] $quotations Les cotations, indexées par case
	 */
	private static function getExpiredShown(\structure\Structure $eStructure, array $quotations): array {

		$isTrackable = fn(Quotation $eQuotation) => $eQuotation['cQuotationProduct']->notEmpty();

		if(array_any($quotations, $isTrackable) === FALSE) {
			return $quotations;
		}

		$tracked = TrackingLib::getByStructure($eStructure);

		return array_filter($quotations, fn(Quotation $eQuotation) => ($isTrackable($eQuotation) and isset($tracked[$eQuotation['id']])) === FALSE);

	}

	/**
	 * Clôt les prix ouverts d'une case sauf le plus récent, qu'elle rend (vide pour une case
	 * sans prix). Une case ne devrait en porter qu'un, mais des écritures concurrentes d'avant
	 * le verrou de la structure en ont laissé deux sur certaines, et le plus ancien reviendrait
	 * dans la grille quand la ferme vide le champ. Appelée sous ce verrou par chaque geste qui
	 * touche la case, elle résorbe ces doublons au premier passage, sans reprise de données. `updateGrid()` lui passe
	 * aussi les prix périmés, qui se closent de même.
	 */
	private static function closeOlder(array $suggestions, string $date): Suggestion {

		$eSuggestionLatest = array_pop($suggestions) ?? new Suggestion();

		foreach($suggestions as $eSuggestion) {
			self::close($eSuggestion, $date);
		}

		return $eSuggestionLatest;

	}

	/**
	 * Sérialise les écritures de prix d'une structure : la grille, le suivi de nuit et
	 * l'application d'un suivi ferment le prix ouvert d'une case puis en ouvrent un autre,
	 * et deux gestes qui le liraient ensemble laisseraient deux prix ouverts. Aucune ligne
	 * de prix n'existe encore pour une case vide : la ligne de la structure porte le verrou.
	 * Il se prend avant toute lecture de la transaction, pour que les prix relus derrière
	 * lui soient ceux qu'un geste concurrent a validés. Les confirmations de la structure
	 * se sérialisent sur lui aussi (`SubmissionLib::push()`), dans le même ordre.
	 */
	public static function lock(\structure\Structure $eStructure): void {

		\structure\Structure::model()
			->select('id')
			->whereId($eStructure)
			->getForUpdate();

	}

	/**
	 * Rejoue les cotations suivies et réécrit celles dont le prix a bougé.
	 *
	 * Tourne chaque nuit. Ne touche que ce qui a changé d'au moins
	 * AUTOMATIC_THRESHOLD : un tarif qui bouge de deux centimes ne mérite ni une
	 * ligne d'historique, ni de faire croire au producteur qu'on a décidé pour
	 * lui.
	 *
	 * Chaque réécriture datte le prix et journalise une confirmation sur la
	 * cotation concernée — c'est ce qui maintient l'accès complet du producteur
	 * sans qu'il ait à repasser.
	 */
	public static function updateTracked(bool $write = TRUE): array {

		$cTracking = Tracking::model()
			->select([
				'structure' => \structure\Structure::getSelection(),
				'quotation',
			])
			->getCollection();

		$stats = ['tracked' => $cTracking->count(), 'changed' => 0, 'unchanged' => 0, 'orphan' => 0];

		$byStructure = [];

		foreach($cTracking as $eTracking) {
			$byStructure[$eTracking['structure']['id']]['eStructure'] = $eTracking['structure'];
			$byStructure[$eTracking['structure']['id']]['quotations'][$eTracking['quotation']['id']] = TRUE;
		}

		foreach($byStructure as $tracking) {

			$eStructure = $tracking['eStructure'];

			// Une seule lecture par structure : les propositions se calculent pour
			// toutes ses cotations d'un coup, et n'en garder qu'une reviendrait à
			// refaire le même travail autant de fois qu'elle en suit.
			$cQuotation = self::getByStructure($eStructure);

			foreach($tracking['quotations'] as $quotationId => $ignore) {

				// Une cotation suivie mais absente des propositions du jour n'a rien à
				// suivre : elle est hors saison, ou son référentiel a été décoché. Ce
				// n'est pas une anomalie, mais ça doit se compter — sans quoi le total
				// des suivies ne retombe jamais sur celui des traitées, et une vraie
				// panne passerait pour ce cas-là.
				if($cQuotation->offsetExists($quotationId) === FALSE) {

					$stats['orphan']++;

					continue;

				}

				$changed = self::updateTrackedQuotation($eStructure, $cQuotation[$quotationId], $write);

				$stats[$changed ? 'changed' : 'unchanged']++;

			}

		}

		return $stats;

	}

	/**
	 * Applique le suivi à une cotation, hors du cron de nuit.
	 *
	 * Appelée quand le producteur vient d'allumer l'interrupteur : attendre la nuit
	 * lui laisserait un écran qui annonce le suivi automatique au-dessus d'un prix
	 * qu'il a saisi à la main, sans qu'il sache lequel des deux fait foi.
	 *
	 * La cotation est relue depuis les propositions du jour : celle que porte
	 * l'appelant vient du formulaire et n'a ni produits rattachés ni proposition.
	 */
	public static function applyTracking(\structure\Structure $eStructure, Quotation $eQuotation): bool {

		// Sans suivi, rien à appliquer : le prix appartient au producteur, et le
		// recalculer parce qu'il vient de toucher à ses produits lui écraserait sa
		// saisie sans qu'il l'ait demandé.
		if(isset(TrackingLib::getByStructure($eStructure)[$eQuotation['id']]) === FALSE) {
			return FALSE;
		}

		$cQuotation = self::getByStructure($eStructure);

		if($cQuotation->offsetExists($eQuotation['id']) === FALSE) {
			return FALSE;
		}

		return self::updateTrackedQuotation($eStructure, $cQuotation[$eQuotation['id']], TRUE);

	}

	/**
	 * Réécrit les deux circuits d'une cotation suivie, si le prix a bougé.
	 */

	private static function updateTrackedQuotation(\structure\Structure $eStructure, Quotation $eQuotation, bool $write): bool {

		if($eQuotation['paused'] ?? FALSE) {
			return FALSE;
		}

		$today = \Clock::date();
		$endsAt = self::getValidUntil();
		$changed = FALSE;
		$extended = FALSE;

		// Une écriture juge les prix ouverts sous le verrou de la structure, pas sur ceux
		// que les propositions ont lus : la grille de la ferme a pu les changer entre-temps.
		if($write) {

			Suggestion::model()->beginTransaction();

			self::lock($eStructure);

			$suggestionsOpen = self::getOpenByStructure($eStructure, [$eQuotation['id']]);

		}

		foreach([Suggestion::PRIVATE => 'proposalPrivate', Suggestion::PRO => 'proposalPro'] as $type => $key) {

			$proposal = $eQuotation[$key];

			if($proposal === NULL) {
				continue;
			}

			$eSuggestion = $write ?
				self::closeOlder($suggestionsOpen[$eQuotation['id'].'_'.$type] ?? [], $today) :
				$eQuotation[($type === Suggestion::PRIVATE) ? 'eQuotationSuggestionPrivate' : 'eQuotationSuggestionPro'];

			// Le prix n'a pas bougé : on le **prolonge** au lieu de le réécrire. Sortir
			// ici sans rien faire, comme avant, laissait expirer les prix suivis d'une
			// structure dont le tarif est stable — le suivi ne protégeait donc que ce
			// qui bouge, c'est-à-dire l'inverse de ce dont on a besoin. Le palier garde
			// son rôle, qui est d'éviter une ligne d'historique par nuit, pas
			// d'emporter la validité avec lui.
			if($eSuggestion->notEmpty() and abs((float)$eSuggestion['price'] - $proposal) < QuotationSetting::AUTOMATIC_THRESHOLD) {

				if($write) {

					$eSuggestion['endsAt'] = $endsAt;
					$eSuggestion['updatedAt'] = new \Sql('NOW()');

					Suggestion::model()->update($eSuggestion, $eSuggestion->extracts(['endsAt', 'updatedAt']));

				}

				$extended = TRUE;

				continue;

			}

			$changed = TRUE;

			if($write === FALSE) {
				continue;
			}

			if($eSuggestion->notEmpty()) {
				self::close($eSuggestion, $today);
			}

			$eSuggestionNew = new Suggestion([
				'structure' => $eStructure,
				'quotation' => $eQuotation,
				'type' => $type,
				'startsAt' => $today,
				'endsAt' => $endsAt,
				'price' => $proposal,
			]);

			self::create($eSuggestionNew);

		}

		// La confirmation vaut aussi pour une prolongation : c'est elle qui maintient
		// l'accès complet du producteur, et il n'a pas moins participé parce que son
		// tarif est resté le même.
		if(($changed or $extended) and $write) {
			SubmissionLib::confirmQuotation($eStructure, $eQuotation);
			SubmissionLib::enter($eStructure);
		}

		if($write) {
			Suggestion::model()->commit();
		}

		return $changed;

	}

	/**
	 * Le prix proposé pour chaque cotation, calculé à l'affichage.
	 *
	 * La moyenne, pour chaque produit rattaché, de **son tarif** et de **son prix
	 * en catalogue** ; puis la moyenne de ces prix sur les produits de la
	 * cotation. Rien n'est stocké : la valeur se recalcule à chaque affichage, ce
	 * qui la garde juste sans cron ni copie à entretenir.
	 *
	 * Un produit sans aucun des deux prix ne compte pas — proposer zéro serait
	 * pire que ne rien proposer.
	 */
	private static function addProposals(\Collection $cQuotation, \structure\Structure $eStructure): void {

		foreach($cQuotation as $eQuotation) {
			$eQuotation['proposalPrivate'] = NULL;
			$eQuotation['proposalPro'] = NULL;
			// Ce que chaque produit apporte au prix proposé, dans l'unité de la
			// cotation. Sans ce détail, la confirmation du suivi automatique ne peut
			// annoncer qu'un total : c'est précisément ce total qu'un producteur ne
			// reconnaît pas, parce qu'il moyenne des produits qu'il ne compare pas.
			$eQuotation['proposalDetail'] = [];
		}

		if($cQuotation->empty()) {
			return;
		}

		$offers = self::getOfferPrices($eStructure);
		$prices = [];
		$details = [];

		foreach($cQuotation as $eQuotation) {

			$factorTarget = self::UNITS[$eQuotation['unit']['fqn'] ?? ''] ?? NULL;

			if($factorTarget === NULL) {
				continue;
			}

			foreach($eQuotation['cQuotationProduct'] ?? new \Collection() as $eQuotationProduct) {

				$eProduct = $eQuotationProduct['product'];
				$unit = self::UNITS[self::getUnitFqn($eProduct['unit']) ?? ''] ?? NULL;

				if($unit === NULL or $unit[0] !== $factorTarget[0]) {
					continue;
				}

				// Le prix est ramené à l'unité de la cotation : un produit vendu au
				// bouquet de 500 g ne se compare pas au kilo sans conversion.
				$factor = $unit[1] / $factorTarget[1];

				foreach([Suggestion::PRIVATE => 'privatePrice', Suggestion::PRO => 'proPrice'] as $type => $property) {

					$sources = [];

					// Un zéro n'est pas un prix mais un champ vide : le compter tire la
					// moyenne vers le bas, et MIN_PRICE ne rattrape que le cas où il est
					// seul. Même règle que ProductLib::getCatalogPrices(), qui doit
					// proposer exactement ce que la nuit calculera.
					if($eProduct[$property] > 0) {
						$sources[] = (float)$eProduct[$property];
					}

					// Les offres de la variante, et rien d'autre : la tête de famille de son contenant
					// ne sert plus de secours (décidé le 2026-09-08). En « prix propre à chaque
					// variante » elle ne porte aucun prix, et le repli ne pouvait donc ramener qu'un
					// prix mort.
					foreach($offers[$eProduct['id']][$type] ?? [] as $price) {

						if($price > 0) {
							$sources[] = $price;
						}

					}

					if($sources === [] or $factor <= 0) {
						continue;
					}

					$price = array_sum($sources) / count($sources) / $factor;

					if($price < self::MIN_PRICE or $price > self::MAX_PRICE) {
						continue;
					}

					$prices[$eQuotation['id']][$type][] = $price;

					$details[$eQuotation['id']][$eProduct['id']]['name'] = $eProduct['name'];
					$details[$eQuotation['id']][$eProduct['id']][$type] = round($price, 2);

				}

			}

		}

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE => 'proposalPrivate', Suggestion::PRO => 'proposalPro'] as $type => $key) {

				$values = $prices[$eQuotation['id']][$type] ?? [];

				if($values !== []) {
					$eQuotation[$key] = round(array_sum($values) / count($values), 2);
				}

			}

			$eQuotation['proposalDetail'] = array_values($details[$eQuotation['id']] ?? []);

		}

	}

	/**
	 * Les prix catalogue d'une structure, par produit et par circuit.
	 *
	 * Un produit peut figurer dans plusieurs catalogues à des prix différents ;
	 * tous comptent, et la moyenne se fait avec le tarif du produit.
	 *
	 * Un catalogue supprimé n'en fait pas partie. Ses offres restent en base — la
	 * suppression passe le catalogue en `deleted` sans rien détruire —, et les
	 * compter fait peser sur le prix proposé des tarifs que la structure ne
	 * pratique plus. Mesuré sur « Ail sec au kg » chez Jardins Duranty : trois
	 * offres sur quatre venaient de catalogues supprimés et tiraient la
	 * proposition particulier de 11,30 € à 10,78 €.
	 *
	 * La jointure vaut aussi pour `catalog IS NULL` : une offre de vente directe,
	 * qui n'appartient à aucun catalogue, ne rejoint aucune ligne.
	 */
	private static function getOfferPrices(\structure\Structure $eStructure): array {

		$cOffer = \catalog\Offer::model()
			->join(\catalog\Catalog::model(), 'm1.catalog = m2.id')
			->select(['product', 'type', 'price'])
			->where('m1.structure', $eStructure)
			->where('m1.product', '!=', NULL)
			->where('m2.status', \catalog\Catalog::ACTIVE)
			->getCollection();

		$offers = [];

		foreach($cOffer as $eOffer) {

			// Le prix d'une offre est déjà un prix **unitaire**, le conditionnement ne
			// servant qu'à composer le total facturé : une salade à 1 € vendue par six
			// porte price = 1 et packaging = 6, et le client paie 6 €. Vérifié sur les
			// 1 742 offres conditionnées de la base, où le rapport au tarif du produit
			// vaut 0,987. Diviser par le conditionnement divisait donc le prix par six.
			$offers[$eOffer['product']['id']][$eOffer['type']][] = (float)$eOffer['price'];

		}

		return $offers;

	}

	/**
	 * L'unité du produit se ramène-t-elle à celle de la cotation ?
	 *
	 * Sortie de addProducts() parce que deux endroits doivent répondre la même
	 * chose : l'affichage, qui écarte de la liste le produit qui ne pèse sur aucun
	 * prix, et la coupure du suivi, qui doit éteindre l'automatisme quand il ne
	 * reste plus une seule source utilisable. Les laisser diverger donnait un
	 * interrupteur allumé au-dessus de « Rattachez un produit ».
	 */
	/**
	 * L'unité standard qu'une unité de produit désigne, personnalisée comprise.
	 *
	 * Tout ce qui décide d'une conversion passe par ici : sans ce point unique,
	 * l'affichage et le calcul lisent `fqn` directement et écartent les unités
	 * personnalisées chacun de son côté.
	 *
	 * Suppose `fqn` et `singular` présents dans la sélection de l'unité.
	 */
	public static function getUnitFqn(\product\Unit $eUnit): ?string {

		if($eUnit->empty()) {
			return NULL;
		}

		if(($eUnit['fqn'] ?? NULL) !== NULL) {
			return $eUnit['fqn'];
		}

		return self::UNIT_LABELS[mb_strtolower(trim((string)($eUnit['singular'] ?? '')))] ?? NULL;

	}

	/**
	 * Les espèces de la structure qu'une cotation accepte.
	 *
	 * Celles dont la référence est l'espèce de la cotation, plus celles qui n'ont
	 * aucune référence : `Product::checkPlant()` laisse passer les secondes faute
	 * de pouvoir les comparer, la liste proposée dit donc la même chose que la
	 * règle. Les produits **sans** espèce ne sont pas concernés ici — ils n'ont pas
	 * d'identifiant à faire figurer dans la liste, c'est la requête qui les garde.
	 */
	public static function getAttachablePlants(\structure\Structure $eStructure, Quotation $eQuotation): \Collection {

		// Les espèces vivent dans la base de la structure, la mercuriale dans la base commune.
		return \structure\StructureLib::runByStructures(new \Collection([$eStructure]), fn(\structure\Structure $eStructure) => \plant\Plant::model()
			->select(['id', 'name', 'reference'])
			->whereStructure($eStructure)
			->or(
				fn() => $this->whereReference($eQuotation['plant']),
				fn() => $this->whereReference(NULL),
			)
			->getCollection())[$eStructure['id']];

	}

	/**
	 * Les unités de la structure qui se ramènent à celle d'une cotation.
	 *
	 * Sert à borner l'autocomplétion du panneau de rattachement : un produit à la
	 * botte sur une cotation au kilo est refusé par `Product::checkUnit()`, le
	 * proposer ne mène qu'à un message d'erreur. Les unités d'une structure sont
	 * clonées à sa création, donc lues chez elle et pas dans le catalogue de base.
	 */
	public static function getConvertibleUnits(\structure\Structure $eStructure, Quotation $eQuotation): \Collection {

		$quotationFqn = $eQuotation['unit']['fqn'] ?? NULL;

		if($quotationFqn === NULL) {
			return new \Collection();
		}

		$cUnit = \product\UnitLib::getByStructure($eStructure);

		return $cUnit->find(fn($eUnit) => self::isConvertible(self::getUnitFqn($eUnit), $quotationFqn));

	}

	public static function isConvertible(?string $productFqn, string $quotationFqn): bool {

		$unit = self::UNITS[$productFqn ?? ''] ?? NULL;
		$family = self::UNITS[$quotationFqn][0] ?? NULL;

		return ($unit !== NULL and $unit[0] === $family);

	}

	/**
	 * Les produits de la structure qui alimentent chaque cotation.
	 *
	 * Ils sont montrés sous le prix, à la place d'une étiquette d'origine : voir
	 * ses propres produits dit d'où vient le chiffre bien mieux que le mot
	 * « constaté », et laisse repérer d'un coup d'œil un rattachement erroné.
	 */

	private static function addProducts(\Collection $cQuotation, \structure\Structure $eStructure): void {

		if($cQuotation->empty()) {
			return;
		}

		// Anti-join sur le produit plutôt qu'un filtre après coup : le statut du
		// produit décide de la ligne, il n'a pas à être rapatrié ni testé en PHP.
		// `m1.` sur toutes les colonnes de gauche — les deux modules partagent
		// `structure`, `status` et `product`, et une colonne non qualifiée y désigne
		// la mauvaise table.
		$cQuotationProduct = Product::model()
			->select([
				'quotation', 'status',
				'product' => ['name', 'vignette', 'profile', 'privatePrice', 'proPrice', 'variantOf' => ['name'], 'unit' => ['fqn', 'singular']],
			])
			->join(\product\Product::model(), 'm1.product = m2.id')
			// Un produit retiré du catalogue garde son tarif, qui n'est plus pratiqué :
			// le laisser peser sur un prix ferait entrer dans les relevés de prix une valeur
			// que la structure elle-même a cessé d'afficher. Le filtre est **ici** et
			// non dans le cron, pour que l'écran et le calcul de nuit comptent les mêmes
			// produits — c'est cette divergence-là qui produit les prix inexplicables.
			->where('m2.status', \product\Product::ACTIVE)
			->where('m1.structure', $eStructure)
			->where('m1.quotation', 'IN', $cQuotation->getIds())
			// Les acceptés **et** les suggérés : les premiers alimentent le prix, les
			// seconds attendent une réponse et se rendent à côté. Les refusés restent
			// dehors — c'est ce qu'ils veulent dire.
			->where('m1.status', 'IN', [Product::ACCEPTED, Product::SUGGESTED])
			->getCollection();

		foreach($cQuotation as $eQuotation) {
			$eQuotation['cQuotationProduct'] = new \Collection();
			$eQuotation['cQuotationProductSuggested'] = new \Collection();
			$eQuotation['productsIgnored'] = 0;
		}

		foreach($cQuotationProduct as $eQuotationProduct) {

			$eQuotation = $cQuotation[$eQuotationProduct['quotation']['id']];

			// Un produit dont l'unité ne se ramène pas à celle de la cotation ne pèse
			// sur aucun prix : le montrer ici ferait croire qu'il a compté. Il est
			// annoncé à part, parce que son volume manque bel et bien au calcul.
			if(self::isConvertible(self::getUnitFqn($eQuotationProduct['product']['unit']), $eQuotation['unit']['fqn']) === FALSE) {
				$eQuotation['productsIgnored']++;
				continue;
			}

			// Le nom que la reconnaissance lit, posé ici pour que l'UI n'ait pas à le composer :
			// deux variantes d'une même famille sous la même cotation ne se distinguent pas sans lui.
			$eQuotationProduct['product']['recognitionName'] = QuotationLib::getRecognitionName($eQuotationProduct['product']);

			$key = ($eQuotationProduct['status'] === Product::SUGGESTED) ? 'cQuotationProductSuggested' : 'cQuotationProduct';

			$eQuotation[$key][] = $eQuotationProduct;

		}

	}

	/**
	 * Compare deux noms sans tenir compte des accents ni de la casse.
	 *
	 * Sans ça « Échalote » se range après « Tomate », l'accent pesant plus lourd
	 * qu'une lettre dans l'ordre des octets.
	 */
	public static function compareNames(string $a, string $b): int {
		return strcmp(self::getSortKey($a), self::getSortKey($b));
	}

	/**
	 * L'état de chaque prix : confirmé, périmé, proposé, ou rien.
	 *
	 * C'est ce que l'écran de saisie montre sous chaque champ, et c'est la seule
	 * chose qui le rend actionnable — sans elle, vingt lignes de champs préremplis
	 * ne disent pas lesquels demandent un geste.
	 *
	 * ⚠️ Cette lecture-ci ne borne **pas** la validité, contrairement à celle qui
	 * remplit `eQuotationSuggestion*` : un prix périmé doit se voir, justement parce
	 * qu'il ne compte plus. Les deux cohabitent, et il ne faut pas les confondre —
	 * trois endroits comptent les prix « publiés » depuis la première, et y verser
	 * les périmés les ferait mentir.
	 */
	public static function addStates(\Collection $cQuotation, \structure\Structure $eStructure): void {

		foreach($cQuotation as $eQuotation) {
			$eQuotation['statePrivate'] = NULL;
			$eQuotation['statePro'] = NULL;
		}

		if($cQuotation->empty()) {
			return;
		}

		// Le dernier prix connu par cotation et par circuit, valide ou non. Le tri
		// place le plus récent en dernier : il écrase.
		$cSuggestion = Suggestion::model()
			->select(['quotation', 'type', 'price', 'startsAt', 'endsAt', 'updatedAt'])
			->whereStructure($eStructure)
			->whereQuotation('IN', $cQuotation->getIds())
			->sort(['endsAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$last = [];

		foreach($cSuggestion as $eSuggestion) {
			$last[$eSuggestion['quotation']['id']][$eSuggestion['type']] = $eSuggestion;
		}

		$today = \Clock::date();

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE => 'statePrivate', Suggestion::PRO => 'statePro'] as $type => $key) {

				$eSuggestion = $last[$eQuotation['id']][$type] ?? NULL;
				$proposal = $eQuotation[($type === Suggestion::PRIVATE) ? 'proposalPrivate' : 'proposalPro'] ?? NULL;

				if($eSuggestion !== NULL and self::isClosedByCorrection($eSuggestion)) {
					$eSuggestion = NULL;
				}

				if($eSuggestion === NULL) {

					// Rien de déclaré : c'est une proposition tirée des produits et des
					// catalogues, ou une case vide.
					$eQuotation[$key] = ($proposal === NULL) ? NULL : ['state' => 'proposed'];

					continue;

				}

				$eQuotation[$key] = ($eSuggestion['endsAt'] >= $today) ?
					['state' => 'valid', 'age' => self::getDays($eSuggestion['updatedAt']), 'remaining' => self::getDays($today, $eSuggestion['endsAt'])] :
					['state' => 'expired', 'age' => self::getDays($eSuggestion['endsAt']), 'price' => (float)$eSuggestion['price']];

			}

		}

	}

	/**
	 * Le nombre de jours entre deux dates, jamais négatif.
	 */
	public static function getDays(string $from, ?string $until = NULL): int {

		$from = mb_substr($from, 0, 10);
		$until = ($until === NULL) ? \Clock::date() : mb_substr($until, 0, 10);

		return max(0, (int)round((strtotime($until) - strtotime($from)) / 86400));

	}

	/**
	 * Pose sur chaque cotation les bornes qui déclenchent l'avertissement de saisie.
	 *
	 * Le double et la moitié de la référence du jour. Ce n'est pas un désaccord avec
	 * le marché qu'on signale — un prix peut légitimement s'en écarter — mais l'ordre
	 * de grandeur, qui trahit la virgule oubliée et le tarif saisi à la caisse quand
	 * la cotation est au kilo.
	 */

	public static function addGuards(\Collection $cQuotation): void {

		foreach($cQuotation as $eQuotation) {
			$eQuotation['guardPrivate'] = NULL;
			$eQuotation['guardPro'] = NULL;
		}

		if($cQuotation->empty()) {
			return;
		}

		$prices = ReferenceLib::getGuardPrices($cQuotation->getIds());

		foreach($cQuotation as $eQuotation) {

			$reference = $prices[$eQuotation['id']] ?? [];

			foreach([Suggestion::PRIVATE => 'guardPrivate', Suggestion::PRO => 'guardPro'] as $type => $key) {

				if(isset($reference[$type]) === FALSE or $reference[$type] <= 0) {
					continue;
				}

				$eQuotation[$key] = [
					'min' => round($reference[$type] / 2, 2),
					'max' => round($reference[$type] * 2, 2),
				];

			}

		}

	}

	/**
	 * Range une collection de cotations par secteur, puis par titre (l'espèce, sinon le
	 * nom), puis par nom.
	 *
	 * Le tri par titre est ce qui garantit que les cotations d'une même espèce se suivent
	 * dans le tableau, chacune avec la vignette de l'espèce (`TableUi::getVignette()`).
	 */
	public static function sortByPlant(\Collection $cQuotation): \Collection {

		return $cQuotation->sort(function(Quotation $a, Quotation $b) {

			// Le rang est porté par la filière et non par le lecteur : les six de
			// Ouvretaferme dans leur ordre, puis celles d'un groupe dans l'ordre où il les
			// a créées. Une ferme qui alimente deux groupes voit donc les deux séries se
			// suivre, sans qu'aucun écran ait à dire lequel passe devant.
			$sector = self::getSectorRank($a['sector']) <=> self::getSectorRank($b['sector']);

			if($sector !== 0) {
				return $sector;
			}

			// Une cotation sans espèce se range à sa place alphabétique sous son
			// propre nom, et non en fin de liste : les reléguer créait une catégorie
			// « autres » qui n'existe pas dans la tête du producteur.
			$plant = self::compareNames($a->getSortName(), $b->getSortName());

			if($plant !== 0) {
				return $plant;
			}

			// Sous un même nom, la cotation de l'espèce passe devant celle qui n'en a pas.
			$empty = $a['plant']->empty() <=> $b['plant']->empty();

			return ($empty !== 0) ? $empty : self::compareNames($a['name'], $b['name']);

		});

	}

	/**
	 * De quoi comparer deux filières : son groupe, son rang, puis son identifiant.
	 *
	 * Une filière de Ouvretaferme n'a pas de groupe et passe donc devant. L'identifiant
	 * départage deux groupes différents, dont les rangs se recouvrent.
	 */
	private static function getSectorRank(Sector $eSector): array {

		return [
			$eSector['community']->empty() ? 0 : 1,
			$eSector['position'],
			$eSector['id'],
		];

	}

	public static function getSortKey(string $name): string {

		return str_replace(
			['à', 'â', 'ä', 'é', 'è', 'ê', 'ë', 'î', 'ï', 'ô', 'ö', 'ù', 'û', 'ü', 'ç', 'œ'],
			['a', 'a', 'a', 'e', 'e', 'e', 'e', 'i', 'i', 'o', 'o', 'u', 'u', 'u', 'c', 'oe'],
			mb_strtolower($name)
		);

	}

	/**
	 * L'état de la saisie d'une structure : ce qui est publié, ce qui expire.
	 *
	 * C'est ce qui remplace la frise des mois. Sans fenêtre calendaire, la
	 * question n'est plus « ai-je saisi ce mois-ci ? » mais « mes prix sont-ils
	 * encore valables ? ».
	 */
	public static function getStatus(\Collection $cQuotation, \structure\Structure $eStructure): array {

		$status = [
			'published' => 0,
			'expiring' => 0,
			'nextExpiry' => NULL,
			'nextExpiryCount' => 0,
			// Les trois états que l'en-tête annonce, comptés sur les champs et non sur
			// les cotations : une cotation dont un seul des deux prix est périmé
			// demande un geste, et l'en-tête doit le dire.
			'expired' => 0,
			'proposed' => 0,
			// Ce qui décide de la carte d'automatisation : ce qu'on peut déléguer, ce
			// qui l'est déjà, et ce qui attend un produit.
			'eligible' => 0,
			'running' => 0,
			'blocked' => 0,
			'paused' => 0,
		];

		$soon = \Clock::now()->modify('today')->modify('+15 day')->format('Y-m-d');

		foreach($cQuotation as $eQuotation) {

			if($eQuotation['paused'] ?? FALSE) {

				$status['paused']++;

				continue;

			}

			foreach(['statePrivate', 'statePro'] as $key) {

				$state = $eQuotation[$key] ?? NULL;

				if($state === NULL) {
					continue;
				}

				if($state['state'] === 'expired') {
					$status['expired']++;
				}
				if($state['state'] === 'proposed') {
					$status['proposed']++;
				}

			}

			if(($eQuotation['trackable'] ?? FALSE) === FALSE) {
				$status['blocked']++;
			} else if($eQuotation['tracked'] ?? FALSE) {
				$status['running']++;
			} else {
				$status['eligible']++;
			}

			foreach(['eQuotationSuggestionPrivate', 'eQuotationSuggestionPro'] as $property) {

				$eSuggestion = $eQuotation[$property];

				if($eSuggestion->empty()) {
					continue;
				}

				// Toute ligne en base est une déclaration : il n'y a plus de prix
				// calculé qui dormirait sans être publié.
				$status['published']++;

				if($eSuggestion['endsAt'] <= $soon) {
					$status['expiring']++;
				}

				// Combien de prix partagent cette échéance, et non seulement quand tombe
				// la première : une saison qui se ferme fait expirer deux prix le 31/08
				// quand les cent vingt autres tiennent jusqu'à la mi-octobre, et annoncer
				// la seule date faisait croire à une échéance générale.
				if($status['nextExpiry'] === NULL or $eSuggestion['endsAt'] < $status['nextExpiry']) {
					$status['nextExpiry'] = $eSuggestion['endsAt'];
					$status['nextExpiryCount'] = 1;
				} else if($eSuggestion['endsAt'] === $status['nextExpiry']) {
					$status['nextExpiryCount']++;
				}

			}

		}

		return $status;

	}

	/**
	 * Enregistre les prix saisis sur la page de prix de la structure.
	 */
	public static function updateFromInput(\structure\Structure $eStructure, array $input): int {
		return self::updateGrid($eStructure, self::getByStructure($eStructure), $input);
	}

	/**
	 * Enregistre les prix saisis sur une grille, celle de la page de la structure (`getByStructure()`) ou celle d'une
	 * collecte (`ResponseLib::answerStructure()`), qui porte ses prix en cours (`fillOpen()`). Un prix posté hors
	 * d'elle ne s'écrit pas.
	 *
	 * Les valeurs passent par build(), donc par les contraintes du schéma : rien
	 * n'entre ici qui n'entrerait par l'API. Un champ vidé efface le prix plutôt
	 * que de le laisser à sa valeur préremplie — se taire est une réponse.
	 *
	 * Ce qui reste à la charge du code, c'est ce que build() ne peut pas savoir :
	 * que la cotation postée appartient bien aux relevés de prix servis.
	 *
	 * `$minimum` est le nombre de prix exigé, nul quand l'appelant l'a déjà jugé (`ResponseLib::checkPrices()`).
	 */
	public static function updateGrid(\structure\Structure $eStructure, \Collection $cQuotation, array $input, int $minimum = QuotationSetting::MINIMUM_PRICES): int {

		$fw = new \FailWatch();

		$suggestionsToSave = [];
		$keysToClose = [];
		$quotationsExpired = [];

		foreach((array)($input['price'] ?? []) as $key => $value) {

			[$quotationId, $type] = array_pad(explode('_', (string)$key, 2), 2, NULL);

			// Le nom du champ n'adresse plus que la ligne : ce qu'il contient est
			// validé par build(), qui relit la cotation et confronte le canal à
			// l'énumération du modèle. Une clé qui ne désigne rien de recevable ne
			// produit donc pas un silence, mais un fail nommé.
			if($cQuotation->offsetExists((int)$quotationId) === FALSE) {
				continue;
			}

			$eQuotation = $cQuotation[(int)$quotationId];

			// La case que le champ désigne, où se relit le prix ouvert au moment d'écrire.
			$keyOpen = $eQuotation['id'].'_'.$type;

			// Un champ vidé ne passe pas par build(), qui refuserait un circuit inconnu :
			// un tel circuit ne désigne aucune case, et ne clôt donc rien.
			if(trim((string)$value) === '') {

				if(in_array($type, [Suggestion::PRIVATE, Suggestion::PRO], TRUE)) {

					$keysToClose[] = $keyOpen;

					$state = $eQuotation[($type === Suggestion::PRIVATE) ? 'statePrivate' : 'statePro'] ?? NULL;

					if(($state['state'] ?? NULL) === 'expired') {
						$quotationsExpired[$keyOpen] = $eQuotation;
					}

				}

				continue;

			}

			// Une ligne neuve à chaque fois : la table est temporelle, on n'écrase
			// jamais un prix, on clôt le précédent et on en ouvre un autre.
			// La cotation posée d'avance : le refus du prix la nomme, y compris quand
			// build() refuse celle qui est postée.
			$eSuggestionNew = new Suggestion(['structure' => $eStructure, 'quotation' => $eQuotation]);

			$eSuggestionNew->build(['quotation', 'type'], [
				'quotation' => (int)$quotationId,
				'type' => $type,
			]);

			// buildIndex() pour le prix seul : c'est lui qui nomme l'erreur
			// price[<cotation>_<canal>], donc qui la fait apparaître sous le champ
			// fautif plutôt que dans le bandeau global.
			$eSuggestionNew->buildIndex(['price'], $input, $key);

			// `offsetExists` et non `->empty()` : un prix refusé par build() — un zéro,
			// un montant hors bornes — ne pose pas du tout la propriété, et la
			// comparaison qui suit lirait une clé absente. Même mécanisme qu'au
			// rattachement des produits : la notice casse le JSON de la réponse ajax et
			// supprime l'affichage de toutes les erreurs, y compris celle qu'on vient
			// d'enregistrer. Le fail est posé, $fw->validate() plus bas s'en charge.
			if($eSuggestionNew->offsetExists('price') === FALSE) {
				continue;
			}

			$suggestionsToSave[] = [$keyOpen, $eSuggestionNew];

		}

		// Le plancher des relevés de prix, vérifié avant l'écriture : une transmission
		// d'un ou deux prix n'alimente presque rien et ne rend presque rien à celui
		// qui la fait. Compté sur ce que la structure aura après l'écriture, tous
		// circuits confondus : les prix postés, plus ceux déjà en cours que le
		// formulaire ne touche pas — une vue filtrée ou une saisie partielle ne poste
		// qu'une partie des lignes, et une structure à cent cinquante prix ne doit
		// pas se voir refuser d'en confirmer trois.
		$kept = 0;

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE => 'eQuotationSuggestionPrivate', Suggestion::PRO => 'eQuotationSuggestionPro'] as $type => $property) {

				if(
					$eQuotation[$property]->notEmpty() and
					array_key_exists($eQuotation['id'].'_'.$type, (array)($input['price'] ?? [])) === FALSE
				) {
					$kept++;
				}

			}

		}

		if(count($suggestionsToSave) + $kept < $minimum) {
			\Fail::log('Suggestion::prices.minimum');
		}

		// Une seule validation pour tout le formulaire : les erreurs sont nommées
		// price[<cotation>_<canal>] par buildIndex(), donc rendues sous le champ
		// fautif. Rien n'est écrit tant qu'une ligne est mauvaise — sinon le
		// producteur verrait la moitié de sa saisie enregistrée sans le savoir.
		$fw->validate();

		$quotationsExpired = self::getExpiredShown($eStructure, $quotationsExpired);

		$today = \Clock::date();
		$endsAt = self::getValidUntil();
		$written = 0;

		// Chaque correction ferme une ligne et en ouvre une autre : interrompue entre les
		// deux, la grille garderait des prix fermés sans leur remplaçant. Les prix à clore
		// se relisent sous le verrou de la structure et non sur la grille lue plus haut,
		// qu'un envoi concurrent ou le suivi de nuit a pu changer depuis.
		Suggestion::model()->beginTransaction();

		self::lock($eStructure);

		// Les prix périmés de la case se closent avec le prix en cours, comme pour une réponse sans compte
		// (`ResponseLib::updatePrices()`) : effacé le jour même, le prix en cours se supprime, et le périmé
		// reviendrait dans le champ.
		$suggestionsOpen = self::getOpenByStructure($eStructure, $cQuotation->getIds(), withExpired: TRUE);
		$isValid = fn(Suggestion $eSuggestion) => ($eSuggestion['endsAt'] >= $today);

		foreach($keysToClose as $keyOpen) {

			$suggestions = $suggestionsOpen[$keyOpen] ?? [];

			// La case était déjà vide à l'écran : la collecte d'un réseau ne montre pas un prix périmé, et l'y
			// laisser vide n'efface rien
			if(isset($quotationsExpired[$keyOpen]) === FALSE and array_any($suggestions, $isValid) === FALSE) {
				continue;
			}

			$eSuggestionOld = self::closeOlder($suggestions, $today);

			if($eSuggestionOld->notEmpty()) {
				self::close($eSuggestionOld, $today);
				$written++;
			}

		}

		foreach($suggestionsToSave as [$keyOpen, $eSuggestionNew]) {

			$eSuggestionOld = self::closeOlder($suggestionsOpen[$keyOpen] ?? [], $today);
			$written++;

			// Un prix inchangé ne mérite pas une ligne de plus dans l'historique : on
			// repousse simplement son échéance. C'est ce qui garde la table petite,
			// une ligne par changement et non une par confirmation. Confirmer sans rien
			// changer reste une confirmation : le prix repart pour toute sa validité.
			// C'est même le cas courant, et le seul geste qu'on demande à une structure
			// qui n'a pas délégué la mise à jour.
			if(
				$eSuggestionOld->notEmpty() and
				$isValid($eSuggestionOld) and
				abs((float)$eSuggestionOld['price'] - (float)$eSuggestionNew['price']) < 0.005
			) {

				// Confirmer sans corriger reste un geste du producteur : l'échéance
				// repart, et la date de dernière modification aussi. C'est elle qui
				// décide de son accès aux relevés de prix.
				$eSuggestionOld['endsAt'] = $endsAt;
				$eSuggestionOld['updatedAt'] = new \Sql('NOW()');

				self::update($eSuggestionOld, ['endsAt', 'updatedAt']);

				continue;

			}

			if($eSuggestionOld->notEmpty()) {
				self::close($eSuggestionOld, $today);
			}

			$eSuggestionNew['startsAt'] = $today;
			$eSuggestionNew['endsAt'] = $endsAt;

			self::create($eSuggestionNew);

		}

		if($suggestionsToSave !== []) {
			SubmissionLib::enter($eStructure);
		}

		Suggestion::model()->commit();

		return $written;

	}

	/**
	 * Une ligne close par une correction, et non périmée d'elle-même.
	 *
	 * `close()` la borne au plus tard à la veille du jour où elle écrit `updatedAt` : sa fin
	 * précède alors sa dernière écriture, ce qu'une ligne arrivée à échéance ne fait jamais.
	 */
	public static function isClosedByCorrection(Suggestion $eSuggestion): bool {
		return $eSuggestion['endsAt'] < mb_substr($eSuggestion['updatedAt'], 0, 10);
	}

	/**
	 * Clôt une ligne à la veille du jour donné, ou à son échéance si elle est déjà passée :
	 * clore ne prolonge jamais, sinon un prix périmé qu'on reconfirme redeviendrait valable
	 * sur toute la période où il ne l'était plus, et les arrêtés à venir le compteraient.
	 *
	 * Une ligne ouverte le jour même est supprimée plutôt que close : la borner
	 * la veille de son propre début donnerait un intervalle vide, et aucune
	 * référence figée n'en dépend puisque la publication a REFERENCE_DELAY jours
	 * de retard.
	 */
	public static function close(Suggestion $eSuggestion, string $date): void {

		// Une correction du jour même ne laisse pas de pierre tombale : la ligne
		// n'aurait vécu que quelques minutes et polluerait l'historique.
		if($eSuggestion['startsAt'] >= $date) {
			self::delete($eSuggestion);
			return;
		}

		$eSuggestion['endsAt'] = min($eSuggestion['endsAt'], new \DateTime($date)->modify('-1 day')->format('Y-m-d'));
		$eSuggestion['updatedAt'] = new \Sql('NOW()');

		self::update($eSuggestion, ['endsAt', 'updatedAt']);

	}

}
?>

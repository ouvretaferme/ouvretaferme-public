<?php
namespace quotation;

class CollectLib extends CollectCrud {

	const SCOPE_ALL = 'all';
	const SCOPE_RESTRICTED = 'restricted';

	/**
	 * Les réglages du relevé d'une collecte, qui s'écrivent ensemble, et la colonne du réseau dont
	 * chacun part.
	 */
	const SETTINGS = [
		'minimum' => 'quotationMinimum',
		'trimLow' => 'quotationTrimLow',
		'trimHigh' => 'quotationTrimHigh',
		'ratioHigh' => 'quotationRatioHigh',
		'ratioLow' => 'quotationRatioLow',
		'outside' => 'quotationOutside',
	];

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'description', 'departments', 'organic', 'endsAt'];
	}

	/**
	 * Le périmètre et la date de fin ne se reprennent pas : une collecte à qui on les changerait
	 * en cours de route ne compterait plus les mêmes réponses qu'à son ouverture. Ce qui se
	 * corrige est ce que les destinataires lisent.
	 */
	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name', 'description'];
	}

	/**
	 * Le hash est posé ici et non par l'appelant : c'est lui que porte l'adresse donnée aux
	 * fermes, et il se tire jusqu'à en trouver un que le réseau n'emploie pas encore.
	 */
	public static function create(Collect $e): void {

		$e->expects(['community']);

		do {
			$e['hash'] = $e->getNewHash();
		} while(self::hasHash($e['community'], $e['hash']));

		parent::create($e);

	}

	public static function hasHash(\structure\Structure $eStructureCommunity, string $hash): bool {

		return Collect::model()
			->whereCommunity($eStructureCommunity)
			->whereHash($hash)
			->exists();

	}

	public static function getByCommunity(\structure\Structure $eStructureCommunity): \Collection {

		$cCollect = Collect::model()
			->select(Collect::getSelection())
			->whereCommunity($eStructureCommunity)
			->sort(['endsAt' => SORT_DESC, 'id' => SORT_DESC])
			->getCollection(index: 'id');

		self::fillScope($cCollect);

		return $cCollect;

	}

	/**
	 * Pose sur chaque collecte les deux listes de son périmètre, la troisième, les
	 * départements, étant une colonne de la ligne, les fermes arrêtées à sa fin, et les fermes et
	 * réponses que le réseau en a exclues.
	 */
	private static function fillScope(\Collection $cCollect): void {

		$ccSection = CollectSectionLib::getByCollects($cCollect);
		$ccSector = CollectSectorLib::getByCollects($cCollect);
		$arrested = CollectStructureLib::getByCollects($cCollect);
		$excludedStructure = CollectStructureLib::getExcludedByCollects($cCollect);
		$excludedResponse = CollectResponseLib::getExcludedByCollects($cCollect);

		foreach($cCollect as $eCollect) {
			$eCollect['cSection'] = $ccSection[$eCollect['id']];
			$eCollect['cSector'] = $ccSector[$eCollect['id']];
			$eCollect['arrested'] = $arrested[$eCollect['id']];
			$eCollect['excluded'] = [
				'structure' => $excludedStructure[$eCollect['id']],
				'response' => $excludedResponse[$eCollect['id']],
			];
		}

	}

	/**
	 * Les collectes d'un réseau garnies comme leur onglet les montre, que le tableau de bord du
	 * groupe relit telles quelles : avec `$manage`, toutes, leur décompte et leurs fermes à relancer ;
	 * sinon celles que `$eUser` voit, avec l'état de ses fermes.
	 *
	 * L'appelant filtre ensuite, jamais avant : `find()` copie ses éléments
	 * (`framework/core/Data.php:743`), et une copie tirée plus tôt ne verrait pas ce qui est posé
	 * ici sur l'original.
	 */
	public static function getFilledByCommunity(\structure\Structure $eStructureCommunity, bool $manage, \user\User $eUser): \Collection {

		if($manage === FALSE) {

			$cCollect = self::getByCommunity($eStructureCommunity);

			self::fillAnswersUser($cCollect, self::getStructuresUser($eStructureCommunity, $eUser, $cCollect));
			self::fillToFill($eStructureCommunity, $eUser, $cCollect);

			return self::getVisibles($cCollect, FALSE);

		}

		$cCollect = self::getByCommunity($eStructureCommunity);

		// La roue d'une ligne porte la relance de sa collecte : elle se compte sur les populations
		// entières, que le périmètre de chaque collecte réduit ensuite.
		$reminders = CommunityLib::countRemindable($eStructureCommunity, $cCollect);

		self::fillAnswers($eStructureCommunity, $cCollect);

		foreach($cCollect as $eCollect) {
			$eCollect['remindable'] = $reminders[$eCollect['id']] ?? 0;
		}

		return $cCollect;

	}

	/**
	 * Les collectes ouvertes, de la fin la plus proche à la plus lointaine.
	 *
	 * Un réseau en tient plusieurs à la fois depuis le lot « collectes » : ce qui les distingue
	 * est leur périmètre, pas leur date.
	 */
	public static function getOpens(\Collection $cCollect): \Collection {

		return $cCollect
			->find(fn(Collect $eCollect) => $eCollect->isOpen())
			->sort(['endsAt' => SORT_ASC, 'id' => SORT_ASC]);

	}

	/**
	 * Les collectes terminées, dans l'ordre de la collection qu'elles filtrent : `getByCommunity()`
	 * trie par `endsAt` décroissant, donc de la fin la plus récente à la plus ancienne.
	 *
	 * `getOpens()` retrie en sens inverse, et l'asymétrie est voulue : une échéance se lit de la
	 * plus proche à la plus lointaine, un historique du dernier au premier.
	 */
	public static function getCloseds(\Collection $cCollect): \Collection {

		return $cCollect->find(fn(Collect $eCollect) => $eCollect->isOpen() === FALSE);

	}

	/**
	 * La collecte d'un réseau, périmètre posé.
	 *
	 * Une route d'écriture la relit par là et non par `getById()` : c'est `cSection` et
	 * `cSector` qui réduisent les populations, et une collecte lue sans eux ferait lever la
	 * réduction au lieu de ne rien filtrer.
	 */
	public static function getByIdForCommunity(\structure\Structure $eStructureCommunity, ?int $collectId): Collect {

		if($collectId === NULL) {
			return new Collect();
		}

		$select = Collect::getSelection();
		$select['community'] = ['name'];

		// La signature du mot nomme son auteur : un délégué chargé par sa clé étrangère ne porte
		// que son id, les deux colonnes du nom se demandent.
		$select['wordBy'] = ['firstName', 'lastName'];

		$cCollect = Collect::model()
			->select($select)
			->whereCommunity($eStructureCommunity)
			->whereId($collectId)
			->getCollection(index: 'id');

		self::fillScope($cCollect);

		return $cCollect->first() ?? new Collect();

	}

	/**
	 * La collecte qu'une adresse ou un formulaire nomme, ouverte ou terminée.
	 *
	 * Par son hash, ou par le jeton de trente caractères que portent les e-mails partis avant lui.
	 * Lue dans les collectes du réseau et jamais dans la table : une page servie sous le nom d'un
	 * réseau n'a rien à dire de la collecte d'un autre, et deux réseaux peuvent porter le même hash.
	 */
	public static function getByReference(\structure\Structure $eStructureCommunity, ?string $reference): Collect {

		if($reference === NULL or $reference === '') {
			return new Collect();
		}

		return self::getByCommunity($eStructureCommunity)
			->find(fn(Collect $eCollect) => ($eCollect['hash'] === $reference or $eCollect['token'] === $reference))
			->first() ?? new Collect();

	}

	/**
	 * La collecte qu'un lien qui n'en nomme aucune ouvre : la collecte ouverte dont la fin est la
	 * plus proche parmi celles qui visent la réponse.
	 *
	 * Une réponse neuve n'a pas encore de code postal, donc pas de département : elle prend la
	 * plus proche des collectes ouvertes à tous, qui est celle que le réseau adresse au public.
	 *
	 * Une collecte en bio ne se prend que par une réponse en bio, ou par une réponse neuve, qui
	 * dira son mode à l'étape qui le demande et n'y comptera qu'en bio (`applyScope()`). Une
	 * réponse déjà écrite ne repasse pas par cette étape : sans mode, elle n'en dira plus.
	 */
	public static function getForResponse(\structure\Structure $eStructureCommunity, Response $eResponse): Collect {

		[$department, $organic] = $eResponse->empty() ?
			[NULL, NULL] :
			[self::getDepartment($eResponse['legalCountry'], $eResponse['legalPostcode']), $eResponse['organic']];

		return self::getOpens(self::getByCommunity($eStructureCommunity))
			->find(fn(Collect $eCollect) => (
				self::keepsDepartment($eCollect, $department) and
				($eCollect['organic'] === Collect::ALL or $eResponse->empty() or $organic === Response::YES)
			))
			->first() ?? new Collect();

	}

	/**
	 * La collecte qui borne une écriture : celle que le formulaire a nommée, et aucune autre.
	 *
	 * L'écriture ne se résout pas comme l'affichage. `ResponseLib::updatePrices()` ferme toute
	 * cotation de la grille reçue dont le champ est vide, sans pouvoir distinguer la case vidée de
	 * la case absente : la grille doit donc être celle du formulaire, et non celle que le réseau
	 * donnerait au même instant. Une collecte ouverte entre les deux instants la changerait et
	 * jetterait des prix que la ferme vient de saisir, éprouvé sur la réponse 11570 du réseau 6325,
	 * sept prix ouverts avant et cinq après.
	 *
	 * `$eCollectNamed` est la collecte que l'envoi nomme, telle que `getByReference()` l'a résolue,
	 * vide quand il ne nomme rien ou rien de connu : une écriture la reprend telle quelle et jamais
	 * le repli de l'affichage, que `$eCollectDisplay` ne porte que pour une lecture. Aucun défaut
	 * sur ce dernier : l'oubli répondrait par la grille la plus large, qui est celle qui efface des
	 * prix. `checkResponse()` refuse ensuite la collecte vide comme la collecte terminée.
	 */
	public static function getForWrite(bool $write, Collect $eCollectNamed, Collect $eCollectDisplay): Collect {

		if($write === FALSE) {
			return $eCollectDisplay;
		}

		return $eCollectNamed;

	}

	/**
	 * Refuse une écriture du formulaire public hors d'une collecte ouverte.
	 *
	 * Le formulaire ne s'affiche déjà que dans ce cas, mais un envoi se rejoue, et une collecte se
	 * termine entre l'affichage et le clic. Une collecte vide est refusée comme une collecte
	 * terminée : un envoi qui n'en nomme aucune n'a pas de grille, et `ResponseLib::updatePrices()`
	 * ferme tout prix que la grille reçue ne porte pas.
	 */
	public static function checkResponse(Collect $eCollect): void {

		if($eCollect->empty() or $eCollect->acceptResponse() === FALSE) {
			Collect::fail('closed');
		}

	}

	/**
	 * Une réponse sans compte n'est rangée dans aucun sous-groupe, faute d'utilisateur : une
	 * collecte qui en coche un ne la vise pas, quel que soit son département.
	 */
	private static function keepsDepartment(Collect $eCollect, ?string $department): bool {

		if($eCollect['cSection']->notEmpty()) {
			return FALSE;
		}

		return ($eCollect['departments'] === [] or in_array($department, $eCollect['departments'], TRUE));

	}

	private static function getDepartment(\user\Country $eCountry, ?string $postcode): ?string {
		return QuotationSetting::getAreaDepartment($eCountry->notEmpty() ? $eCountry['code'] : NULL, $postcode);
	}

	/**
	 * Les trois populations d'un réseau : les fermes rattachées, les réponses sans compte et
	 * les adresses invitées qui n'ont pas encore répondu. C'est sur elles que se posent un
	 * périmètre, un décompte, une demande et une relance.
	 *
	 * Pour une collecte arrêtée, les fermes rattachées comprennent celles qu'elle a arrêtées et
	 * qui ont quitté le groupe depuis : `applyScope()` la réduit ensuite à ces seules fermes.
	 */
	public static function getPopulations(\structure\Structure $eStructureCommunity, Collect $eCollect = new Collect()): array {

		$structuresArrested = ($eCollect->notEmpty() and $eCollect->isArrested()) ? array_keys($eCollect['arrested']) : [];

		$cResponse = ResponseLib::getByCommunity($eStructureCommunity);
		$cInvitationPending = InvitationLib::getPendingByCommunity($eStructureCommunity, $cResponse);
		$cStructure = CommunityLib::getMembers($eStructureCommunity, $structuresArrested);

		return [$cStructure, $cResponse, $cInvitationPending];

	}

	/**
	 * Les trois populations réduites au périmètre d'une collecte, dans l'ordre reçu.
	 *
	 * Le croisement des listes est une intersection : une collecte qui coche un sous-groupe et
	 * deux départements vise les fermes qui sont dans l'un et dans les autres. Une liste vide
	 * ne filtre pas, et une collecte sans aucune liste vise tout le réseau.
	 *
	 * La réduction se fait ici, sur les populations, et non dans `addAnswers()` : c'est cette
	 * paire que lisent `getRequests()`, `getReminders()` et `getRespondentCounts()`, dont le
	 * `total` que `freeze()` fige compterait sinon tout le réseau pour une collecte restreinte.
	 *
	 * `$cAffiliation` porte les rattachements du groupe de la collecte, lus par
	 * `AffiliationLib::getByCommunity()`, quand l'appelant les a déjà : le gabarit du groupe les
	 * lit aussi, et une réponse ne les lit qu'une fois. Vide, ils se lisent ici.
	 *
	 * Les fermes et les réponses que le réseau a exclues de la collecte sortent d'abord, quel que soit
	 * le périmètre : c'est par ici que l'exclusion atteint la liste, le décompte, les demandes, les
	 * relances, l'arrêt et le gel.
	 */
	public static function applyScope(Collect $eCollect, \Collection $cStructure, \Collection $cResponse, \Collection $cInvitationPending, \Collection $cAffiliation = new \Collection()): array {

		if($eCollect->empty()) {
			return [$cStructure, $cResponse, $cInvitationPending];
		}

		// Seulement quand il y a une exclusion : `find()` copie les éléments, et une collecte sans
		// périmètre rend sinon les collections reçues telles quelles (`fillAnswersUser()`).
		if($eCollect['excluded']['structure'] !== []) {
			$cStructure = $cStructure->find(fn(\structure\Structure $eStructureProducer) => in_array($eStructureProducer['id'], $eCollect['excluded']['structure'], TRUE) === FALSE);
		}

		if($eCollect['excluded']['response'] !== []) {
			$cResponse = $cResponse->find(fn(Response $eResponse) => in_array($eResponse['id'], $eCollect['excluded']['response'], TRUE) === FALSE);
		}

		$cStructure = self::applyScopeStructures($eCollect, $cStructure, $cAffiliation);

		// Une réponse sans compte dit son mode de production en répondant, et une réponse qui ne l'a
		// pas dit n'est pas en bio.
		if($eCollect['organic'] === Collect::YES) {

			$cResponse = $cResponse->find(fn(Response $eResponse) => $eResponse['organic'] === Response::YES);

			// Une adresse invitée ne dit son mode qu'en répondant : une collecte en bio la garde
			// jusque-là, pour qu'un réseau en bio puisse relancer les adresses qu'il invite. Sa réponse
			// décide ensuite, par le mode qu'elle déclare. Retirer ici les invitations les écarterait
			// d'une collecte en bio comme un sous-groupe ou un département les écarte.

		}

		if($eCollect['cSection']->empty() and $eCollect['departments'] === []) {
			return [$cStructure, $cResponse, $cInvitationPending];
		}

		$cResponse = $cResponse->find(fn(Response $eResponse) => self::keepsDepartment($eCollect, $eResponse['department']));

		// Une adresse invitée n'a ni compte ni code postal : aucune des trois listes ne peut la
		// placer, donc un périmètre la laisse dehors.
		return [$cStructure, $cResponse, new \Collection()];

	}

	/**
	 * Les fermes du périmètre. Celles d'une collecte arrêtée sont celles qu'elle a arrêtées, le
	 * périmètre déjà appliqué : un sous-groupe se relit sur les rattachements du jour, qui ne
	 * connaissent plus une ferme sortie du groupe.
	 */
	private static function applyScopeStructures(Collect $eCollect, \Collection $cStructure, \Collection $cAffiliation): \Collection {

		if($eCollect->isArrested()) {

			$cStructure = $cStructure->find(fn(\structure\Structure $eStructureProducer) => array_key_exists($eStructureProducer['id'], $eCollect['arrested']));

			// Une ferme arrêtée transmettait ses prix à la fin de la collecte, et c'est ce moment qui
			// compte. `find()` copie les fermes : la population partagée garde la contribution du jour.
			foreach($cStructure as $eStructureProducer) {
				$eStructureProducer['contributes'] = TRUE;
			}

			return $cStructure;

		}

		$eStructureCommunity = $eCollect['community'];

		if($eCollect['cSection']->notEmpty()) {

			if($cAffiliation->empty()) {
				$cAffiliation = \structure\AffiliationLib::getByCommunity($eStructureCommunity);
			}

			\structure\AffiliationLib::fillStructureMembers($cAffiliation, $cStructure);

			$users = \structure\SectionLib::getUsers($eCollect['cSection'], $eCollect['cSection']->getIds());

			$cStructure = $cStructure->find(fn(\structure\Structure $eStructureProducer) => \structure\SectionLib::keepsStructure($eStructureCommunity, $eStructureProducer, $users, bounded: FALSE));

		}

		if($eCollect['departments'] !== []) {
			$cStructure = $cStructure->find(fn(\structure\Structure $eStructureProducer) => in_array($eStructureProducer['department'], $eCollect['departments'], TRUE));
		}

		// Le mode se lit en dernier, sur les seules fermes que les deux listes ont gardées, et pour
		// une collecte en bio seulement : `applyScope()` sert chaque page des collectes du réseau.
		// Une ferme sans production active n'a pas de mode, donc n'est pas en bio.
		if($eCollect['organic'] === Collect::YES) {

			$structuresOrganic = array_keys(array_filter(ReferenceLib::getOrganic($cStructure->getIds()), fn(string $organic) => $organic === Reference::YES));

			$cStructure = $cStructure->find(fn(\structure\Structure $eStructureProducer) => in_array($eStructureProducer['id'], $structuresOrganic, TRUE));

		}

		return $cStructure;

	}

	/**
	 * Les fermes rattachées qui alimentent les relevés, avec leur département, selon la même
	 * règle que `CommunityLib::getMembers()` (`CommunityLib::fillContributes()`).
	 *
	 * Relues ici plutôt que par `CommunityLib::getMembers()`, qui compte au passage les prix
	 * ouverts de chacune : deux requêtes sur la table des prix dont ni le refus d'un sous-groupe
	 * vide ni une liste de départements n'ont besoin.
	 */
	private static function getTargetStructures(\structure\Structure $eStructureCommunity): \Collection {

		return self::getContributingStructures($eStructureCommunity)
			->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['contributes']);

	}

	/**
	 * Les fermes rattachées qui n'ont pas coupé leur contribution, celles sans atelier coté comprises : la collecte ne
	 * les attend pas, et elles y comptent dès qu'elles ont donné des prix (`CommunityLib::isCounted()`).
	 */
	private static function getContributingStructures(\structure\Structure $eStructureCommunity): \Collection {

		$cAffiliation = \structure\Affiliation::model()
			->select([
				'structureProducer' => ['type', 'isLegal', 'legalPostcode', 'legalCountry' => ['code']],
				'contributes' => new \Sql('MAX(contributesQuotation)', 'bool'),
			])
			->whereStructureCommunity($eStructureCommunity)
			->group(['structureProducer'])
			->getCollection();

		$cStructure = new \Collection();

		foreach($cAffiliation as $eAffiliation) {

			if($eAffiliation['contributes'] === FALSE) {
				continue;
			}

			$eStructureProducer = $eAffiliation['structureProducer'];
			$eStructureProducer['department'] = self::getDepartment($eStructureProducer['legalCountry'], $eStructureProducer['legalPostcode']);
			$eStructureProducer['contributes'] = TRUE;

			$cStructure[$eStructureProducer['id']] = $eStructureProducer;

		}

		CommunityLib::fillContributes($cStructure);

		return $cStructure;

	}

	private static function getTargetResponses(\structure\Structure $eStructureCommunity): \Collection {

		$cResponse = Response::model()
			->select(['legalPostcode', 'legalCountry' => ['code'], 'organic'])
			->whereCommunity($eStructureCommunity)
			->whereStatus(Response::ACTIVE)
			->getCollection();

		foreach($cResponse as $eResponse) {
			$eResponse['department'] = self::getDepartment($eResponse['legalCountry'], $eResponse['legalPostcode']);
		}

		return $cResponse;

	}

	/**
	 * Les départements où le réseau a des destinataires : ceux d'une collecte qui vise tout le
	 * réseau.
	 */
	public static function getDepartments(\structure\Structure $eStructureCommunity): array {

		$departments = array_merge(
			self::getTargetStructures($eStructureCommunity)->getColumn('department'),
			self::getTargetResponses($eStructureCommunity)->getColumn('department')
		);

		$departments = array_values(array_unique(array_filter($departments, fn(?string $department) => $department !== NULL)));

		sort($departments, SORT_NATURAL);

		return $departments;

	}

	/**
	 * Les départements à cocher dans le panneau d'ouverture. Le réseau les tient de son périmètre
	 * d'intervention, y compris ceux où il n'a encore personne.
	 *
	 * Une collecte reprise ajoute ceux qu'elle visait : un département sorti du périmètre depuis
	 * reste coché, plutôt que de disparaître de la copie sans qu'on l'ait décoché.
	 */
	public static function getScopeDepartments(\structure\Community $eCommunity, Collect $eCollectFrom): array {

		$departments = $eCommunity['departments'];

		if($eCollectFrom->notEmpty()) {
			$departments = array_values(array_unique(array_merge($departments, $eCollectFrom['departments'])));
		}

		sort($departments, SORT_NATURAL);

		return $departments;

	}

	public static function countTargets(\structure\Structure $eStructureCommunity, \Collection $cSection, array $departments, string $organic = Collect::ALL): int {

		$eCollect = new Collect([
			'community' => $eStructureCommunity,
			'cSection' => $cSection,
			'departments' => $departments,
			'organic' => $organic,
			'arrestedAt' => NULL,
			'excluded' => ['structure' => [], 'response' => []],
		]);

		[$cStructure, $cResponse] = self::applyScope($eCollect, self::getTargetStructures($eStructureCommunity), self::getTargetResponses($eStructureCommunity), new \Collection());

		return $cStructure->count() + $cResponse->count();

	}

	/**
	 * Ouvre une collecte et pose son périmètre d'un seul geste.
	 *
	 * Un réseau tient plusieurs collectes à la fois : l'unicité qui régnait ici, et le verrou
	 * Redis qui la faisait respecter, sont tombés avec le lot « collectes ».
	 */
	public static function open(\structure\Structure $eStructureCommunity, array $input): Collect {

		// « Tout le réseau » n'efface pas les cases des deux listes : le panneau les masque par
		// `.hide`, qui les laisse dans le formulaire, donc elles arrivent cochées. Les jeter ici
		// et non côté client est aussi ce qui tient contre un envoi forgé.
		if(($input['scope'] ?? self::SCOPE_ALL) !== self::SCOPE_RESTRICTED) {
			$input['sections'] = [];
			$input['departments'] = [];
		}

		$eCollect = new Collect([
			'community' => $eStructureCommunity,
		]);

		$fw = new \FailWatch();

		$eCollect->build(self::getPropertiesCreate(), $input);

		$cSector = SectorLib::getByCommunity($eStructureCommunity);

		// Relu à l'envoi : la dernière filière a pu être désactivée pendant que le formulaire était ouvert.
		if($cSector->empty()) {
			Collect::fail('sectorsDisabled');
		}

		$cCollectSection = self::buildSections($eCollect, $input);
		$cCollectSector = self::buildSectors($eCollect, $input, $cSector);

		$fw->validate();

		$cSection = $cCollectSection->getColumnCollection('section');

		// Un département sans ferme inscrite reste ouvert, le lien de la collecte atteignant
		// aussi les fermes sans compte. Un sous-groupe, lui, ne range que des comptes : sans
		// ferme inscrite, la collecte n'attendrait de prix de personne.
		if(
			$cSection->notEmpty() and
			self::countTargets($eStructureCommunity, $cSection, $eCollect['departments'], $eCollect['organic']) === 0
		) {

			// Quand les mêmes sous-groupes garderaient des fermes en les visant toutes, c'est le mode
			// de production qui vide le périmètre, et le refus le nomme.
			if(
				$eCollect['organic'] === Collect::YES and
				self::countTargets($eStructureCommunity, $cSection, $eCollect['departments']) > 0
			) {
				Collect::fail(($eCollect['departments'] === []) ? 'scopeOrganic' : 'scopeDepartmentsOrganic');
			} else {
				Collect::fail(($eCollect['departments'] === []) ? 'scope' : 'scopeDepartments');
			}

		}

		$fw->validate();

		Collect::model()->beginTransaction();

			self::create($eCollect);

			foreach($cCollectSection as $eCollectSection) {
				CollectSectionLib::create($eCollectSection);
			}

			foreach($cCollectSector as $eCollectSector) {
				CollectSectorLib::create($eCollectSector);
			}

		Collect::model()->commit();

		return $eCollect;

	}

	/**
	 * Une ligne de périmètre par sous-groupe coché, construite avant toute écriture : le
	 * contrôle de `CollectSection` relit le sous-groupe sur le réseau de la collecte, et un
	 * identifiant refusé doit arrêter l'ouverture entière.
	 *
	 * Les lignes portent la collecte elle-même, qui n'a pas encore d'identifiant : elle le
	 * recevra de `create()` avant qu'elles ne s'écrivent, étant le même objet.
	 */
	private static function buildSections(Collect $eCollect, array $input): \Collection {

		$cCollectSection = new \Collection();

		foreach(array_unique((array)($input['sections'] ?? [])) as $section) {

			$eCollectSection = new CollectSection(['collect' => $eCollect]);
			$eCollectSection->build(CollectSectionLib::getPropertiesCreate(), ['section' => $section]);

			$cCollectSection[] = $eCollectSection;

		}

		return $cCollectSection;

	}

	/**
	 * Une ligne par filière cochée, sauf quand elles le sont toutes : le schéma dit qu'aucune
	 * ligne vaut toutes les filières, et écrire les deux formes du même périmètre obligerait
	 * chaque lecteur à les réconcilier. Le réseau qui en ajoute une plus tard l'inclut alors.
	 *
	 * Le même encodage rend « aucune filière » indistinguable de « toutes », d'où le refus :
	 * l'absence de ligne étant le périmètre le plus large, laisser passer la liste vide
	 * donnerait l'inverse exact du geste. Un réseau sans aucune filière active n'ouvre pas de
	 * collecte (`open()`).
	 */
	private static function buildSectors(Collect $eCollect, array $input, \Collection $cSector): \Collection {

		$cCollectSector = new \Collection();

		$sectors = array_unique((array)($input['sectors'] ?? []));

		if($sectors === [] and $cSector->notEmpty()) {
			Collect::fail('sectors');
			return $cCollectSector;
		}

		if(count($sectors) === $cSector->count() and array_diff($cSector->getIds(), $sectors) === []) {
			return $cCollectSector;
		}

		foreach($sectors as $sector) {

			$eCollectSector = new CollectSector(['collect' => $eCollect]);
			$eCollectSector->build(CollectSectorLib::getPropertiesCreate(), ['sector' => $sector]);

			$cCollectSector[] = $eCollectSector;

		}

		return $cCollectSector;

	}

	/**
	 * La demande prend le verrou de la relance (`CommunityLib::remindQuotation()`) : `requestedAt` se
	 * pose avant que les messages partent, et une relance qui passerait entre les deux écrirait aux
	 * fermes dont la demande n'a pas encore laissé sa trace.
	 */
	public static function request(\structure\Structure $eStructureCommunity, Collect $eCollect): int {

		if($eCollect->isOpen() === FALSE) {
			throw new \NotExpectedAction('Collect is closed');
		}

		$fw = new \FailWatch();

		$lock = 'quotation-request-'.$eCollect['id'];
		$sent = 0;

		\Cache::redis()->lock(
			$lock,
			function() use($eStructureCommunity, $eCollect, $lock, &$sent) {

				// Cache::lock() ne rend pas la clé quand onSuccess lève : sans ce finally, un refus
				// bloquerait la demande et la relance jusqu'à l'expiration du verrou.
				try {

					if(ResponseLib::checkAsk($eStructureCommunity, $eCollect)) {
						$sent = self::requestLocked($eStructureCommunity, $eCollect);
					}

				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => CommunityMail::fail('sendLocked'),
			60
		);

		$fw->validate();

		return $sent;

	}

	private static function requestLocked(\structure\Structure $eStructureCommunity, Collect $eCollect): int {

		[$cStructure, $cResponse, $cInvitationPending] = self::applyScope($eCollect, ...self::getPopulations($eStructureCommunity));

		$messages = CommunityLib::getRequests($eStructureCommunity, $eCollect, $cStructure, $cResponse, $cInvitationPending);

		$fw = new \FailWatch();

		// Les destinataires se comptent avant de marquer la demande : partie vers personne, elle
		// fermerait la porte à celle qui suivra l'invitation des premières fermes.
		if($messages === []) {

			Collect::fail('requestedNobody');

		} else {

			$eCollect['requestedAt'] = \Clock::datetime();

			$affected = Collect::model()
				->select(['requestedAt'])
				->whereRequestedAt(NULL)
				->update($eCollect);

			if($affected === 0) {
				Collect::fail('requested');
			}

		}

		$fw->validate();

		CommunityMailLib::send($eStructureCommunity, $eCollect, CommunityMail::REQUEST, $messages);

		return count($messages);

	}

	/**
	 * Marque la collecte comme ayant servi un relevé, au premier message parti.
	 *
	 * L'envoi se reprend adresse par adresse quand il s'interrompt : la date reste celle du
	 * premier message, qui est l'instant où le mot a cessé d'être corrigeable.
	 */
	public static function markReported(Collect $eCollect): void {

		if($eCollect->isReported()) {
			return;
		}

		$eCollect['reportedAt'] = \Clock::datetime();

		// Le relevé parti ne se reconstruit plus : les prix bruts des fermes hors réseau, qui ne
		// servaient qu'à cela, s'effacent avec la date qui ferme la reconstruction (décidé le
		// 2026-11-07).
		Collect::model()->beginTransaction();

		try {

			Collect::model()
				->select(['reportedAt'])
				->update($eCollect);

			CollectDailyLib::deleteOutsideByCollect($eCollect);

		}
		catch(\Exception $e) {
			Collect::model()->rollBack();
			throw $e;
		}

		Collect::model()->commit();

	}

	/**
	 * Écrit le mot que le réseau adresse aux fermes avec le relevé, et qui l'a écrit quand.
	 *
	 * `word` n'est pas dans `getPropertiesUpdate()`, que la reprise d'une collecte emploie
	 * aussi : le mot s'écrit de la clôture à l'envoi du relevé, quand le nom et la description
	 * ont déjà cessé de pouvoir l'être.
	 *
	 * Le verrou est celui de l'envoi (`CommunityLib::sendReport()`), comme pour `rebuild()` : le mot
	 * écrit pendant que le relevé part ne serait pas celui que les fermes reçoivent.
	 */
	public static function updateWord(Collect $eCollect, array $input): void {

		if($eCollect->acceptWord() === FALSE) {
			throw new \NotExpectedAction('Collect report not sendable yet or already sent');
		}

		$fw = new \FailWatch();

		$eCollect->build(['word'], $input);

		$fw->validate();

		// Un champ vide posté est le geste qui retire le mot : la signature part avec lui, sinon
		// les trois colonnes se contredisent et désignent un texte qui n'existe plus.
		$cleared = ($eCollect['word'] === NULL);

		$eCollect['wordAt'] = $cleared ? NULL : \Clock::datetime();
		$eCollect['wordBy'] = $cleared ? new \user\User() : \user\ConnectionLib::getOnline();

		$lock = 'quotation-report-'.$eCollect['id'];

		\Cache::redis()->lock(
			$lock,
			function() use($eCollect, $lock) {

				// Comme dans `rebuild()` : sans ce finally, un échec bloquerait l'envoi et le mot
				// jusqu'à l'expiration du verrou.
				try {
					self::updateWordLocked($eCollect);
				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => Collect::fail('wordLocked'),
			60
		);

		$fw->validate();

	}

	private static function updateWordLocked(Collect $eCollect): void {

		Collect::model()->beginTransaction();

		try {

			// La page a été lue avant le verrou : un envoi a pu partir depuis, et `reportedAt` ne se
			// pose qu'à son dernier message. La ligne relue et les messages partis décident.
			if(Collect::model()->reloadForUpdate($eCollect, ['reportedAt']) === FALSE) {
				throw new \NotExistsAction('Collect');
			}

			$reportStarted = CommunityMail::model()
				->whereCollect($eCollect)
				->whereType(CommunityMail::REPORT)
				->exists();

			// Rien n'est écrit avant ce point : `commit()` ferme la transaction sans rien valider, là
			// où `rollBack()` remettrait à zéro toute la pile de la connexion, appelant compris.
			if($eCollect->isReported() or $reportStarted) {
				Collect::model()->commit();
				Collect::fail('wordSent');
				return;
			}

			Collect::model()
				->select(['word', 'wordAt', 'wordBy'])
				->update($eCollect);

		}
		catch(\Exception $e) {
			Collect::model()->rollBack();
			throw $e;
		}

		Collect::model()->commit();

	}

	/**
	 * Règle le relevé d'une collecte terminée, pour elle seule, et le reconstruit s'il a déjà été
	 * construit. Avant le gel, les réglages attendent le gel, qui les prend au lieu de ceux du
	 * réseau ; aucun choix ne se reporte sur le réseau, qui ne règle que les valeurs de départ.
	 *
	 * Le verrou est celui de l'envoi (`CommunityLib::sendReport()`) : un relevé reconstruit pendant
	 * qu'il part ferait recevoir aux fermes deux relevés différents. `reportedAt` ne se posant qu'au
	 * dernier message, c'est l'existence d'un message parti, relue dans la transaction, qui dit que
	 * l'envoi a commencé.
	 *
	 * Rend si le relevé a été reconstruit, et non seulement réglé.
	 */
	public static function rebuild(Collect $eCollect, array $input): bool {

		$fw = new \FailWatch();

		$eCollect->build(array_keys(self::SETTINGS), $input);

		$fw->validate();

		$lock = 'quotation-report-'.$eCollect['id'];
		$rebuilt = FALSE;

		\Cache::redis()->lock(
			$lock,
			function() use($eCollect, $lock, &$rebuilt) {

				// Cache::lock() ne rend pas la clé quand onSuccess lève : sans ce finally, un échec
				// bloquerait l'envoi et la reconstruction jusqu'à l'expiration du verrou.
				try {
					$rebuilt = self::rebuildLocked($eCollect);
				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => Collect::fail('rebuildLocked'),
			// Le délai ne sert qu'à rendre la clé quand le processus meurt sans passer par le
			// finally. Une reconstruction en est loin, bornée aux réponses d'une seule collecte.
			60
		);

		$fw->validate();

		return $rebuilt;

	}

	private static function rebuildLocked(Collect $eCollect): bool {

		Collect::model()->beginTransaction();

		try {

			// La page a été lue avant le verrou : le gel de la nuit a pu prendre la collecte, et un
			// envoi partir, depuis. La ligne relue décide de la branche.
			$eCollectLocked = new Collect(['id' => $eCollect['id']]);

			Collect::model()
				->select(['reportedAt', 'answered', 'minimum'])
				->option('for-update')
				->get($eCollectLocked);

			$reportStarted = CommunityMail::model()
				->whereCollect($eCollect)
				->whereType(CommunityMail::REPORT)
				->exists();

			// Un envoi parti entre la lecture de la page et le verrou : un refus qu'on explique, pas
			// une erreur, puisque deux personnes du réseau peuvent agir en même temps. Rien n'est
			// écrit avant ce point : `commit()` ferme la transaction sans rien valider, là où
			// `rollBack()` remettrait à zéro toute la pile de la connexion, appelant compris.
			if($eCollectLocked['reportedAt'] !== NULL or $reportStarted) {
				Collect::model()->commit();
				Collect::fail('rebuildSent');
				return FALSE;
			}

			$properties = array_keys(self::SETTINGS);

			if($eCollectLocked->isFrozen()) {

				if($eCollectLocked['minimum'] === NULL) {
					throw new \NotExpectedAction('Collect frozen without kept answers');
				}

				$eCollect['rebuilt'] = TRUE;

				self::refreezePrices($eCollect);

				$properties = array_merge($properties, ['builtAt', 'rebuilt', 'outsideStructures']);

			}

			Collect::model()
				->select($properties)
				->update($eCollect);

		}
		catch(\Exception $e) {
			Collect::model()->rollBack();
			throw $e;
		}

		Collect::model()->commit();

		return $eCollectLocked->isFrozen();

	}

	/**
	 * Pose sur une collecte les réglages du réseau, sans rien écrire : le gel les copie ainsi quand
	 * aucun n'a été posé avant lui, et le panneau des réglages en part.
	 */
	public static function applyCommunitySettings(Collect $eCollect, \structure\Community $eCommunity): void {

		foreach(self::SETTINGS as $property => $propertyCommunity) {
			$eCollect[$property] = $eCommunity[$propertyCommunity];
		}

	}

	/**
	 * Les réglages du relevé d'une collecte, par propriété. Une collecte qui n'a pas encore les siens lit ceux du
	 * réseau, hors `outside` qu'une collecte gelée avant que ses réponses ne soient conservées porte déjà.
	 */
	public static function getSettings(Collect $eCollect, \structure\Community $eCommunity): array {

		$settings = [];

		foreach(self::SETTINGS as $property => $propertyCommunity) {

			$own = (
				$eCollect['minimum'] !== NULL or
				($property === 'outside' and $eCollect['outside'] !== NULL)
			);

			$settings[$property] = $own ? $eCollect[$property] : $eCommunity[$propertyCommunity];

		}

		return $settings;

	}

	/**
	 * Les fermes et les réponses sans compte du réseau dont les prix sont dans la copie de la collecte (`priced`), et
	 * parmi elles celles qui n'y ont pas répondu (`reused`), leurs prix datant d'avant elle.
	 *
	 * Elles se lisent sur la copie et non sur les fermes que l'écran montre : une réponse que le réseau a retirée depuis
	 * n'y est plus, et ses prix comptent toujours.
	 */
	public static function countContributors(Collect $eCollect): array {

		[$cStructure, $cResponse] = CollectDailyLib::getContributors($eCollect);

		$dates = array_merge(
			array_column(self::getAnswersStructure($eCollect, $cStructure), 'answeredAt'),
			array_values(CollectResponseLib::getAnswers($eCollect, $cResponse))
		);

		return [
			'priced' => count($dates),
			'reused' => count(array_filter($dates, fn(?string $date) => $date === NULL)),
		];

	}

	/**
	 * Ce que le relevé deviendrait en le reconstruisant avec les réglages de la collecte, face à
	 * celui qui est publié, sans rien écrire : le calcul est celui de la reconstruction
	 * (`freezePrices()`), sur les réponses que le gel a conservées et avec les exclusions du réseau à
	 * l'heure qu'il est, qui ont pu changer depuis.
	 */
	public static function getPreview(Collect $eCollect): array {
		return self::calculatePreview($eCollect, $eCollect);
	}

	/**
	 * La même lecture, avec les réglages en cours de saisie dans le panneau.
	 *
	 * L'entrée passe par `build()` comme à la reconstruction : l'aperçu n'obéit pas à des bornes que
	 * le bouton refuserait ensuite. La collecte construite ici n'est jamais écrite.
	 */
	public static function getPreviewSettings(Collect $eCollect, array $input): array {

		$fw = new \FailWatch();

		$eCollectPreview = new Collect($eCollect->getArrayCopy());
		$eCollectPreview->build(array_keys(self::SETTINGS), $input);

		$fw->validate();

		return self::calculatePreview($eCollect, $eCollectPreview);

	}

	private static function calculatePreview(Collect $eCollect, Collect $eCollectPreview): array {

		$grid = ReferenceLib::getGridByCollect($eCollectPreview, CommunityLib::getExclusions($eCollect['community']), $eCollectPreview->isOutside());

		// Le calcul ne pose pas une case qui ne publie aucun prix : un seuil relevé peut les vider toutes.
		$cQuotationPreview = $grid[(string)$eCollect['community']['id']][CollectPrice::ALL] ?? new \Collection();

		return self::getChanges(CollectPriceLib::getByCollect($eCollect), $cQuotationPreview);

	}

	/**
	 * Ce qui change d'un relevé à l'autre, sur la vente directe du réseau tous modes confondus : une
	 * ligne par cotation dont le prix ou le nombre de fermes bouge, par cotation qui se met à être
	 * publiée et par cotation qui cesse de l'être.
	 *
	 * Rend les prix déplacés (`moved`), par écart décroissant, les cotations nouvelles (`new`) et
	 * celles qui ne seraient plus publiées (`removed`) à part.
	 */
	public static function getChanges(\Collection $cQuotationBefore, \Collection $cQuotationAfter): array {

		$changesMoved = [];
		$changesNew = [];
		$changesRemoved = [];

		foreach($cQuotationAfter as $eQuotation) {

			$after = $eQuotation['resultPrivate'];

			if($after === NULL) {
				continue;
			}

			$before = $cQuotationBefore->offsetExists($eQuotation['id']) ? $cQuotationBefore[$eQuotation['id']]['resultPrivate'] : NULL;

			$row = [
				'eQuotation' => $eQuotation,
				'structuresBefore' => ($before === NULL) ? NULL : $before['n'],
				'structuresAfter' => $after['n'],
				'before' => ($before === NULL) ? NULL : $before['price'],
				'after' => $after['price'],
			];

			if($before === NULL) {
				$changesNew[] = $row;
			} else if($before['n'] !== $after['n'] or round($before['price'], 2) !== round($after['price'], 2)) {
				$changesMoved[] = $row;
			}

		}

		foreach($cQuotationBefore as $eQuotation) {

			$before = $eQuotation['resultPrivate'];

			if($before === NULL) {
				continue;
			}

			if($cQuotationAfter->offsetExists($eQuotation['id']) and $cQuotationAfter[$eQuotation['id']]['resultPrivate'] !== NULL) {
				continue;
			}

			$changesRemoved[] = [
				'eQuotation' => $eQuotation,
				'structuresBefore' => $before['n'],
				'structuresAfter' => NULL,
				'before' => $before['price'],
				'after' => NULL,
			];

		}

		usort($changesMoved, fn(array $row1, array $row2) => abs($row2['after'] - $row2['before']) <=> abs($row1['after'] - $row1['before']));

		return [
			'moved' => $changesMoved,
			'new' => $changesNew,
			'removed' => $changesRemoved,
		];

	}

	/**
	 * Si le relevé qui partira publie au moins un prix. La lecture est celle du PDF, sur les
	 * prix figés de la collecte, et non le décompte de l'écran du relevé, calculé en direct
	 * avant le gel de la nuit.
	 */
	public static function fillPublished(Collect $eCollect): void {
		$eCollect['published'] = PdfLib::getPublished(CollectPriceLib::getByCollect($eCollect), NULL)->notEmpty();
	}

	/**
	 * Terminer une collecte avant le jour de sa fin.
	 *
	 * `closedAt` n'est ni dans `getPropertiesCreate()` ni dans `getPropertiesUpdate()` : elle
	 * s'écrit ici sans rien contourner. Reculer `endsAt` aurait demandé de passer outre le
	 * contrôle qui la veut à venir, et aurait retiré du décompte les réponses du jour même.
	 *
	 * La clôture et l'arrêt des fermes sont atomiques : une collecte close sans ses fermes
	 * arrêtées relirait celles du groupe jusqu'au gel de la nuit.
	 *
	 * La clôture prend le verrou de la demande et de la relance (`request()`,
	 * `CommunityLib::remindQuotation()`) : une relance commencée avant elle irait jusqu'au bout et
	 * écrirait aux fermes d'une collecte terminée.
	 */
	public static function close(Collect $eCollect): void {

		$eCollect->expects(['id']);

		$fw = new \FailWatch();

		$lock = 'quotation-request-'.$eCollect['id'];

		\Cache::redis()->lock(
			$lock,
			function() use($eCollect, $lock) {

				// Cache::lock() ne rend pas la clé quand onSuccess lève : sans ce finally, un échec
				// bloquerait la demande et la relance jusqu'à l'expiration du verrou.
				try {
					self::closeLocked($eCollect);
				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => Collect::fail('closeLocked'),
			60
		);

		$fw->validate();

	}

	private static function closeLocked(Collect $eCollect): void {

		$eCollect['closedAt'] = \Clock::datetime();

		Collect::model()->beginTransaction();

		$closed = Collect::model()
			->select(['closedAt'])
			->whereClosedAt(NULL)
			->update($eCollect);

		if($closed > 0) {
			self::arrest($eCollect);
		}

		Collect::model()->commit();

	}

	/**
	 * Arrête les fermes membres du périmètre à la fin de la collecte, avec leur confirmation :
	 * la collecte se lit ensuite sur elles (`applyScope()`), et un retrait du groupe ne lui retire
	 * plus ni une ferme, ni sa réponse, ni ses prix.
	 *
	 * Seules les fermes qui comptent dans la collecte sont arrêtées (`CommunityLib::isCounted()`) : ce
	 * sont les seules dont l'arrêté range les prix dans le groupe. Une ferme qui a confirmé sans avoir de
	 * prix dans la collecte y est arrêtée sans réponse, comme elle se lisait la veille
	 * (`getAnswersReader()`). La collecte se relit sous verrou, périmètre compris, pour ne dépendre que de
	 * son identifiant : une seconde exécution la trouve arrêtée et s'arrête là.
	 */
	public static function arrest(Collect $eCollect): void {

		$eCollect->expects(['id']);

		Collect::model()->beginTransaction();

		try {

			Collect::model()
				->select(Collect::getSelection())
				->option('for-update')
				->get($eCollect);

			self::fillScope(new \Collection([$eCollect['id'] => $eCollect]));

			if($eCollect->isArrested()) {
				Collect::model()->commit();
				return;
			}

			[$cStructure] = self::applyScope($eCollect, self::getContributingStructures($eCollect['community']), new \Collection(), new \Collection());

			self::fillCounted($eCollect, $cStructure, self::getAnswersReader($eCollect, $cStructure));

			$arrested = [];

			foreach($cStructure->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['counted']) as $eStructureProducer) {

				CollectStructureLib::create(new CollectStructure([
					'collect' => $eCollect,
					'structure' => $eStructureProducer,
					'answeredAt' => $eStructureProducer['answeredAt'],
					'automatic' => $eStructureProducer['answeredAutomatic'],
				]));

				$arrested[$eStructureProducer['id']] = [
					'answeredAt' => $eStructureProducer['answeredAt'],
					'automatic' => $eStructureProducer['answeredAutomatic'],
				];

			}

			$eCollect['arrestedAt'] = \Clock::datetime();
			$eCollect['arrested'] = $arrested;

			Collect::model()
				->select(['arrestedAt'])
				->update($eCollect);

		}
		catch(\Exception $e) {

			// Comme dans `freezeCollect()` : le gel de la nuit enchaîne les collectes, et la
			// suivante écrirait sinon dans cette transaction avortée.
			Collect::model()->rollBack();

			throw $e;

		}

		Collect::model()->commit();

	}

	/**
	 * La collecte part avec ce qui n'existe que pour elle : son périmètre, son relevé figé et les
	 * réponses copiées qui le fondent, les messages écrits en son nom et le rattachement des réponses qui y ont été envoyées. Les
	 * réponses elles-mêmes et leurs prix restent au réseau, qui les compte dans ses relevés.
	 */
	public static function delete(Collect $e): void {

		$e->expects(['id']);

		Collect::model()->beginTransaction();

		$cCollectSection = CollectSection::model()
			->select(['id'])
			->whereCollect($e)
			->getCollection();

		foreach($cCollectSection as $eCollectSection) {
			CollectSectionLib::delete($eCollectSection);
		}

		$cCollectSector = CollectSector::model()
			->select(['id'])
			->whereCollect($e)
			->getCollection();

		foreach($cCollectSector as $eCollectSector) {
			CollectSectorLib::delete($eCollectSector);
		}

		$cCollectPrice = CollectPrice::model()
			->select(['id'])
			->whereCollect($e)
			->getCollection();

		foreach($cCollectPrice as $eCollectPrice) {
			CollectPriceLib::delete($eCollectPrice);
		}

		CollectAreaLib::deleteByCollect($e);

		CollectDailyLib::deleteByCollect($e);

		CollectStructureLib::deleteByCollect($e);

		$cCollectResponse = CollectResponse::model()
			->select(['id'])
			->whereCollect($e)
			->getCollection();

		foreach($cCollectResponse as $eCollectResponse) {
			CollectResponseLib::delete($eCollectResponse);
		}

		$cCommunityMail = CommunityMail::model()
			->select(['id'])
			->whereCollect($e)
			->getCollection();

		foreach($cCommunityMail as $eCommunityMail) {
			CommunityMailLib::delete($eCommunityMail);
		}

		parent::delete($e);

		Collect::model()->commit();

	}

	/**
	 * Fige les prix et le décompte des collectes finies dont l'arrêté existe, terminées à la main
	 * comprises : sans elles, une collecte close avant sa date resterait sans chiffres jusqu'à ce
	 * jour-là.
	 *
	 * Une collecte finie à sa date n'a pas eu de clôture pour arrêter ses fermes : elle les arrête
	 * ici dès la première nuit, sans attendre l'arrêté de sa date, qui ne s'écrit que deux jours
	 * plus tard et compte au groupe les fermes arrêtées.
	 */
	public static function freeze(): void {

		foreach(self::getFinishedUnfrozen() as $eCollect) {

			try {

				if($eCollect->isArrested() === FALSE) {
					self::arrest($eCollect);
				}

				self::freezeCollect($eCollect);

			}
			catch(\Exception $e) {
				trigger_error('Quotation collect #'.$eCollect['id'].' of community #'.$eCollect['community']['id'].' not frozen: '.get_class($e).' '.$e->getMessage());
			}

		}

	}

	/**
	 * Les collectes finies et pas encore gelées, périmètre posé : celles que le gel de la nuit
	 * reprend.
	 */
	public static function getFinishedUnfrozen(): \Collection {

		$cCollect = Collect::model()
			->select(Collect::getSelection())
			->whereAnswered(NULL)
			->or(
				fn() => $this->whereEndsAt('<', \Clock::date()),
				fn() => $this->whereClosedAt('!=', NULL)
			)
			->sort(['endsAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

		self::fillScope($cCollect);

		return $cCollect;

	}

	private static function freezeCollect(Collect $eCollect): void {

		if($eCollect->acceptFreeze() === FALSE) {
			return;
		}

		// Le gel lit le détail de la date d'évaluation, et un gel écrit une fois : sans ce détail,
		// la collecte resterait à zéro prix pour toujours. Il s'attend donc, jusqu'à la fin de sa
		// rétention : au-delà il n'arrivera plus, et il ne reste à figer que le décompte.
		$date = $eCollect->getValuationDate();

		if(ReferenceLib::isWithinRetention($date) and ReferenceDailyLib::existsByDate($date) === FALSE) {
			return;
		}

		// Les deux écritures sont atomiques, et aucun des deux ordres ne s'en passerait. La garde
		// ci-dessus est `answered === NULL` : des compteurs commités sans les prix sortent la
		// collecte de la sélection pour toujours, et le détail qui les reconstituerait est purgé au
		// bout de `ReferenceLib::DAILY_RETENTION` jours ; des prix commités sans les compteurs l'y
		// laissent, et le gel de la nuit suivante lève alors sur l'`UNIQUE` de la table des prix,
		// toutes les nuits, sans autre trace que la ligne de log de `freeze()`.
		Collect::model()->beginTransaction();

		try {

			// Une reconstruction a pu poser les réglages depuis la sélection de `freeze()` : la ligne relue
			// sous verrou dit lesquels valent, et si une autre exécution du gel a pris la collecte.
			Collect::model()
				->select(['answered', ...array_keys(self::SETTINGS)])
				->option('for-update')
				->get($eCollect);

			if($eCollect->isFrozen()) {
				Collect::model()->commit();
				return;
			}

			// Une exclusion a pu se poser entre la sélection de `freeze()` et le verrou, qu'elle prend
			// aussi : le périmètre relu après lui est celui que le gel copie.
			self::fillScope(new \Collection([$eCollect['id'] => $eCollect]));

			// Les six réglages vont ensemble : posés avant le gel, ils l'emportent tous ; sinon, la
			// collecte reprend tous ceux du réseau.
			if($eCollect['minimum'] === NULL) {
				self::applyCommunitySettings($eCollect, \structure\CommunityLib::getByStructure($eCollect['community']));
			}

			CollectDailyLib::freezeCollect($eCollect, ReferenceLib::getCollectRows($eCollect));

			self::freezePrices($eCollect);

			$counts = self::countAnswers($eCollect, ...self::getFrozenPopulations($eCollect));

			$eCollect['answered'] = $counts['answered'];
			$eCollect['answeredAutomatic'] = $counts['automatic'];
			$eCollect['total'] = $counts['total'];
			$eCollect['pricesByZone'] = TRUE;
			$eCollect['builtAt'] = \Clock::datetime();

			Collect::model()
				->select(['answered', 'answeredAutomatic', 'total', 'pricesByZone', 'outsideStructures', 'builtAt', ...array_keys(self::SETTINGS)])
				->whereAnswered(NULL)
				->update($eCollect);

		}
		catch(\Exception $e) {

			// `rollBack()` remet la pile à zéro quel que soit l'étage, et c'est ici qu'est la
			// transaction la plus extérieure : sans lui, la collecte suivante de la boucle
			// écrirait dans celle-ci, avortée.
			Collect::model()->rollBack();

			throw $e;

		}

		Collect::model()->commit();

	}

	/**
	 * Remplace les prix figés d'une collecte par ceux que ses réponses copiées et ses réglages donnent
	 * maintenant, et date la construction.
	 */
	private static function refreezePrices(Collect $eCollect): void {

		$eCollect['builtAt'] = \Clock::datetime();

		$cCollectPrice = CollectPrice::model()
			->select(['id'])
			->whereCollect($eCollect)
			->getCollection();

		foreach($cCollectPrice as $eCollectPrice) {
			CollectPriceLib::delete($eCollectPrice);
		}

		CollectAreaLib::deleteByCollect($eCollect);

		self::freezePrices($eCollect);

	}

	/**
	 * Exclut des relevés de la collecte les fermes et les réponses sans compte cochées par le réseau.
	 *
	 * Rien n'est effacé chez elles : les prix d'une ferme servent ses autres réseaux et la mercuriale,
	 * ceux d'une réponse les autres collectes du réseau. Elles sortent du périmètre de la collecte
	 * (`applyScope()`), et sur une collecte gelée, leurs réponses copiées sortent du relevé, qui se
	 * reconstruit sans elles, et le décompte se refait.
	 *
	 * Le verrou est celui de l'envoi, comme pour `rebuild()` : le relevé qui part ne doit pas différer
	 * de la page.
	 */
	public static function exclude(Collect $eCollect, \Collection $cStructure, \Collection $cResponse): void {

		$fw = new \FailWatch();

		$lock = 'quotation-report-'.$eCollect['id'];

		\Cache::redis()->lock(
			$lock,
			function() use($eCollect, $cStructure, $cResponse, $lock) {

				// Comme dans `rebuild()` : sans ce finally, un échec bloquerait l'envoi et
				// l'exclusion jusqu'à l'expiration du verrou.
				try {
					self::excludeLocked($eCollect, $cStructure, $cResponse);
				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => Collect::fail('excludeLocked'),
			60
		);

		$fw->validate();

	}

	/**
	 * Les populations que le gel d'une collecte compte, et qu'une exclusion qui le suit recompte : ses
	 * fermes arrêtées (`applyScope()` les borne), les réponses sans compte nées au plus tard le jour
	 * où ses prix se lisent, et les invitations alors en attente. Les prix gelés lisent l'arrêté de
	 * ce jour, où une réponse née après n'a aucun prix : le décompte ne la compte pas davantage. Entre
	 * la fin et le gel passent au moins deux nuits (`page/cron/collect.p.php`), où une autre collecte
	 * ouverte du réseau peut en amener une.
	 */
	private static function getFrozenPopulations(Collect $eCollect): array {

		$until = $eCollect->getValuationDate().' 23:59:59';
		$structuresArrested = $eCollect->isArrested() ? array_keys($eCollect['arrested']) : [];

		$cResponse = ResponseLib::getByCommunity($eCollect['community'])->find(fn(Response $eResponse) => $eResponse['createdAt'] <= $until);
		$cInvitationPending = InvitationLib::getPendingByCommunity($eCollect['community'], $cResponse)->find(fn(Invitation $eInvitation) => $eInvitation['createdAt'] <= $until);
		$cStructure = CommunityLib::getMembers($eCollect['community'], $structuresArrested);

		return [$cStructure, $cResponse, $cInvitationPending];

	}

	private static function excludeLocked(Collect $eCollect, \Collection $cStructure, \Collection $cResponse): void {

		Collect::model()->beginTransaction();

		try {

			// La page a été lue avant le verrou : le gel de la nuit a pu prendre la collecte, une
			// reconstruction changer ses réglages, un envoi partir. La ligne relue décide.
			Collect::model()
				->select(['reportedAt', 'answered', 'answeredAutomatic', 'total', 'outsideStructures', ...array_keys(self::SETTINGS)])
				->option('for-update')
				->get($eCollect);

			$reportStarted = CommunityMail::model()
				->whereCollect($eCollect)
				->whereType(CommunityMail::REPORT)
				->exists();

			// Rien n'est écrit avant ce point : `commit()` ferme la transaction sans rien valider.
			if($eCollect['reportedAt'] !== NULL or $reportStarted) {
				Collect::model()->commit();
				Collect::fail('excludeSent');
				return;
			}

			if($eCollect->isRebuildable() === FALSE) {
				throw new \NotExpectedAction('Collect frozen without kept answers');
			}

			// Le décompte gelé ne se recompte pas : une réponse supprimée depuis le gel n'est plus dans
			// aucune population. Il perd ce que l'exclusion retire, mesuré sur la population du gel avant
			// puis après elle.
			if($eCollect->isFrozen()) {
				self::fillScope(new \Collection([$eCollect['id'] => $eCollect]));
				$populations = self::getFrozenPopulations($eCollect);
				$countsBefore = self::countAnswers($eCollect, ...$populations);
			}

			foreach($cStructure as $eStructureProducer) {
				CollectStructureLib::exclude($eCollect, $eStructureProducer);
			}

			foreach($cResponse as $eResponse) {
				CollectResponseLib::exclude($eCollect, $eResponse);
			}

			if($eCollect->isFrozen()) {

				CollectDailyLib::deleteByRespondents($eCollect, $cStructure, $cResponse);

				self::fillScope(new \Collection([$eCollect['id'] => $eCollect]));

				$countsAfter = self::countAnswers($eCollect, ...$populations);

				$eCollect['answered'] -= $countsBefore['answered'] - $countsAfter['answered'];
				$eCollect['answeredAutomatic'] -= $countsBefore['automatic'] - $countsAfter['automatic'];
				$eCollect['total'] -= $countsBefore['total'] - $countsAfter['total'];

				self::refreezePrices($eCollect);

				Collect::model()
					->select(['answered', 'answeredAutomatic', 'total', 'outsideStructures', 'builtAt'])
					->update($eCollect);

			}

		}
		catch(\Exception $e) {
			Collect::model()->rollBack();
			throw $e;
		}

		Collect::model()->commit();

	}

	/**
	 * Les prix des deux variantes, sans puis avec les fermes hors réseau, calculés sur les réponses
	 * copiées et les réglages de la collecte : ce que le gel écrit, et ce qu'une reconstruction
	 * réécrit.
	 */
	private static function freezePrices(Collect $eCollect): void {

		$exclusions = CommunityLib::getExclusions($eCollect['community']);

		[$gridOutside, $outsideStructures, $respondentsOutside] = ReferenceLib::getFreezeByCollect($eCollect, $exclusions, TRUE);
		[$grid, , $respondents] = ReferenceLib::getFreezeByCollect($eCollect, $exclusions, FALSE);

		CollectPriceLib::freezeCollect($eCollect, $grid, FALSE);
		CollectPriceLib::freezeCollect($eCollect, $gridOutside, TRUE);

		CollectAreaLib::freezeCollect($eCollect, $respondents, FALSE);
		CollectAreaLib::freezeCollect($eCollect, $respondentsOutside, TRUE);

		$eCollect['outsideStructures'] = $outsideStructures;

	}

	/**
	 * Pose les extrêmes sans écrêtage sur les collectes gelées avant qu'ils ne s'écrivent, en
	 * recalculant leurs deux variantes sur les réponses conservées et les réglages de chacune, comme
	 * `freezePrices()`. Une collecte gelée sans réponses conservées (`minimum` NULL) n'a rien à
	 * recalculer. Une fois le relevé envoyé, les réponses hors réseau sont effacées
	 * (`markReported()`) : la variante qui les inclut ne se recalculerait plus que sur une partie de
	 * sa population, et garde son tiret. Rend le nombre de prix écrits.
	 */
	public static function rebuildExtremes(): int {

		$cCollect = Collect::model()
			->select(Collect::getSelection())
			->whereAnswered('!=', NULL)
			->whereMinimum('!=', NULL)
			->where(new CollectPriceModel()->whereCollect(new \Sql('m1.id'))->whereProductHighest(NULL)->existsSql())
			->sort(['id' => SORT_ASC])
			->getCollection();

		self::fillScope($cCollect);

		$updated = 0;

		foreach($cCollect as $eCollect) {

			$exclusions = CommunityLib::getExclusions($eCollect['community']);

			$updated += CollectPriceLib::updateExtremes($eCollect, ReferenceLib::getGridByCollect($eCollect, $exclusions, FALSE), FALSE);

			if($eCollect->isReported() === FALSE) {
				$updated += CollectPriceLib::updateExtremes($eCollect, ReferenceLib::getGridByCollect($eCollect, $exclusions, TRUE), TRUE);
			}

		}

		return $updated;

	}

	/**
	 * Pose les producteurs par zone et les prix par région sur les collectes gelées avant qu'ils
	 * n'existent, sur les réponses conservées et les réglages de chacune, comme `freezePrices()`.
	 * Rejouable : seul ce qui manque s'écrit, et aucun prix déjà figé n'est réécrit. Une fois le relevé
	 * envoyé, les réponses hors réseau sont effacées (`markReported()`) : la variante qui les inclut
	 * ne se recalculerait plus que sur une partie de sa population, et reste sans effectif ni région.
	 * Rend le nombre de zones complétées.
	 */
	public static function rebuildAreas(): int {

		$cCollect = Collect::model()
			->select(Collect::getSelection())
			->whereAnswered('!=', NULL)
			->whereMinimum('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		self::fillScope($cCollect);

		$written = 0;

		foreach($cCollect as $eCollect) {

			$exclusions = CommunityLib::getExclusions($eCollect['community']);

			$written += self::rebuildAreasVariant($eCollect, $exclusions, FALSE);

			if($eCollect->isReported() === FALSE) {
				$written += self::rebuildAreasVariant($eCollect, $exclusions, TRUE);
			}

		}

		return $written;

	}

	private static function rebuildAreasVariant(Collect $eCollect, array $exclusions, bool $outside): int {

		[$grid, , $respondents] = ReferenceLib::getFreezeByCollect($eCollect, $exclusions, $outside);

		return CollectPriceLib::freezeMissingRegions($eCollect, $grid, $outside) + CollectAreaLib::freezeMissing($eCollect, $respondents, $outside);

	}

	private static function countAnswers(Collect $eCollect, \Collection $cStructure, \Collection $cResponse, \Collection $cInvitationPending): array {

		[$cStructureScope, $cResponseScope, $cInvitationScope] = self::applyScope($eCollect, $cStructure, $cResponse, $cInvitationPending);

		self::addAnswers($eCollect, $cStructureScope, $cResponseScope);

		return CommunityLib::getRespondentCounts($eCollect['community'], $eCollect, $cStructureScope, $cResponseScope, $cInvitationScope);

	}

	/**
	 * Le décompte que chaque ligne de la liste affiche, posé sur la collecte.
	 *
	 * Une collecte figée porte le sien, arrêté à son gel. Les autres se comptent sur
	 * les populations du réseau, lues une seule fois pour toutes : `addAnswers()` pose ses
	 * valeurs sur les fermes et les réponses, et chaque tour les lit avant que le suivant ne
	 * les réécrive, l'écriture et la lecture d'un tour n'étant séparées par aucune autre.
	 * Une collecte arrêtée lit les siennes à part, qui comprennent ses fermes sorties du groupe.
	 */
	public static function fillAnswers(\structure\Structure $eStructureCommunity, \Collection $cCollect): void {

		$populations = NULL;

		foreach($cCollect as $eCollect) {

			if($eCollect['answered'] !== NULL) {
				$eCollect['answers'] = ['answered' => $eCollect['answered'], 'automatic' => $eCollect['answeredAutomatic'], 'total' => $eCollect['total']];
				continue;
			}

			if($eCollect->isArrested()) {
				$eCollect['answers'] = self::countAnswers($eCollect, ...self::getPopulations($eStructureCommunity, $eCollect));
				continue;
			}

			$populations ??= self::getPopulations($eStructureCommunity);

			$eCollect['answers'] = self::countAnswers($eCollect, ...$populations);

		}

	}

	/**
	 * Qui a répondu à cette collecte, et ce que chacun y a de prix ouverts.
	 *
	 * Une réponse sans compte a répondu quand elle a envoyé ses prix par l'adresse de cette
	 * collecte (`CollectResponse`), et pas par celle d'une autre ouverte le même jour. Une ferme
	 * membre confirme depuis chez elle, pour tous ses réseaux à la fois : sa réponse est celle qu'elle
	 * lit elle-même (`getAnswersReader()`), une confirmation dans la fenêtre avec au moins un prix dans
	 * les filières de la collecte (décidé le 2026-12-24). Une collecte arrêtée garde les réponses
	 * relevées à sa fin.
	 *
	 * `answeredAutomatic` dit qu'une ferme n'a répondu que par le suivi automatique
	 * (`getConfirmations()`). Sans collecte, il n'y a pas de fenêtre où chercher une saisie, et
	 * aucune réponse ne se dit automatique.
	 */
	public static function addAnswers(Collect $eCollect, \Collection $cStructure, \Collection $cResponse): void {

		if($eCollect->empty()) {

			foreach($cStructure as $eStructureProducer) {
				$eStructureProducer['answered'] = ($eStructureProducer['prices'] > 0);
				$eStructureProducer['answeredAt'] = $eStructureProducer['confirmedAt'];
				$eStructureProducer['answeredAutomatic'] = FALSE;
				$eStructureProducer['pricesCollect'] = $eStructureProducer['pricesNetwork'];
			}

			foreach($cResponse as $eResponse) {
				$eResponse['answered'] = ($eResponse['prices'] > 0);
				$eResponse['answeredAt'] = $eResponse['updatedAt'] ?? $eResponse['createdAt'];
				$eResponse['answeredAutomatic'] = FALSE;
				$eResponse['pricesCollect'] = $eResponse['pricesNetwork'];
			}

			return;

		}

		$eStructureCommunity = $eCollect['community'];
		$open = $eCollect->isOpen();

		[, $until] = self::getWindow($eCollect);

		$confirmed = $eCollect->isArrested() ? self::getAnswersStructure($eCollect, $cStructure) : self::getAnswersReader($eCollect, $cStructure);
		$created = CollectResponseLib::getAnswers($eCollect, $cResponse);

		// `pricesNetwork` est déjà compté sur toutes les cotations du réseau au jour même :
		// il tient lieu de décompte pour une collecte ouverte, dont la fenêtre finit
		// aujourd'hui, mais pas pour une collecte qui borne des filières, qui ne demande pas
		// les mêmes cotations.
		$reuse = ($open and $eCollect['cSector']->empty());

		$pricesCollectStructure = [];
		$pricesCollectResponse = [];

		if($reuse === FALSE) {
			$pricesCollectStructure = CommunityLib::countPrices('structure', $cStructure, $until, $eStructureCommunity, $eCollect);
			$pricesCollectResponse = CommunityLib::countPrices('response', $cResponse, $until, $eStructureCommunity, $eCollect);
		}

		foreach($cStructure as $eStructureProducer) {

			$eStructureProducer['answeredAt'] = $confirmed[$eStructureProducer['id']]['answeredAt'];
			$eStructureProducer['answeredAutomatic'] = $confirmed[$eStructureProducer['id']]['automatic'];
			$eStructureProducer['answered'] = ($eStructureProducer['answeredAt'] !== NULL);
			$eStructureProducer['pricesCollect'] = $reuse ?
				$eStructureProducer['pricesNetwork'] :
				$pricesCollectStructure[$eStructureProducer['id']];

		}

		foreach($cResponse as $eResponse) {

			$eResponse['answeredAt'] = $created[$eResponse['id']];
			$eResponse['answeredAutomatic'] = FALSE;
			$eResponse['answered'] = ($eResponse['answeredAt'] !== NULL);
			$eResponse['pricesCollect'] = $reuse ?
				$eResponse['pricesNetwork'] :
				$pricesCollectResponse[$eResponse['id']];

		}

	}

	private static function getWindow(Collect $eCollect): array {

		$from = substr($eCollect['createdAt'], 0, 10);

		if($eCollect['closedAt'] !== NULL) {
			$until = substr($eCollect['closedAt'], 0, 10);
		} else if($eCollect->isOpen()) {
			$until = \Clock::date();
		} else {
			$until = $eCollect['endsAt'];
		}

		return [$from, $until];

	}

	/**
	 * Les collectes qu'un lecteur voit : toutes pour qui gère le réseau, et pour un membre celles
	 * qui sont ouvertes, celles auxquelles une de ses fermes a répondu, et celles qui ont été
	 * demandées aux fermes ou dont le relevé leur est parti.
	 *
	 * Une collecte ouverte se propose sans demande, sur la page publique du réseau et par les liens
	 * qu'il fait circuler : une ferme qui y a répondu la retrouve après sa fin. Le relevé part sans
	 * exiger de demande (`Collect::acceptReport()`), et une collecte dont le PDF est arrivé par
	 * courriel ne peut pas manquer à la liste.
	 *
	 * Pour un membre, `fillAnswersUser()` est passé avant : la réponse de ses fermes est posée sur
	 * la collecte.
	 */
	public static function getVisibles(\Collection $cCollect, bool $manage): \Collection {

		if($manage) {
			return $cCollect;
		}

		return $cCollect->find(fn(Collect $eCollect) => (
			$eCollect->isListed() or
			$eCollect['userAnswers']['answered'] > 0
		));

	}

	/**
	 * La page des relevés a-t-elle quelque chose à montrer à un membre : une collecte (`getVisibles()`), ou le réglage d'une
	 * ferme qui transmet ses prix ? L'entrée du menu en dépend sur chaque écran du réseau : ce qui demande de lire les fermes
	 * ne se lit que si aucune collecte ne se montre à tous.
	 */
	public static function hasVisible(\structure\Structure $eStructureCommunity, \user\User $eUser): bool {

		$cCollect = Collect::model()
			->select(['endsAt', 'closedAt', 'requestedAt', 'reportedAt'])
			->whereCommunity($eStructureCommunity)
			->getCollection();

		if($cCollect->contains(fn(Collect $eCollect) => $eCollect->isListed())) {
			return TRUE;
		}

		$structuresManaged = self::getStructuresManaged($eUser);

		// Comme `getStructuresTransmitting()`, sans charger les fermes ni leur production
		if(
			$structuresManaged !== [] and
			\structure\Affiliation::model()
				->whereStructureCommunity($eStructureCommunity)
				->whereStructureProducer('IN', $structuresManaged)
				->whereContributesQuotation(TRUE)
				->exists()
		) {
			return TRUE;
		}

		return (
			$cCollect->notEmpty() and
			self::getFilledByCommunity($eStructureCommunity, FALSE, $eUser)->notEmpty()
		);

	}

	/** Les structures que le lecteur gère, qu'elles soient dans le réseau ou non. */
	private static function getStructuresManaged(\user\User $eUser): array {

		return \structure\MemberLib::getByUser($eUser)
			->find(fn(\structure\Member $eMember) => $eMember->isAdmin())
			->getKeys();

	}

	/**
	 * Les fermes du lecteur dans le réseau, par nom, dans la forme que lit le périmètre : celles qu'il a rattachées et
	 * celles qu'il gère, quel que soit le compte qui les a rattachées.
	 *
	 * `contributes` est celui de la ferme et non celui du rattachement du lecteur : un associé qui
	 * transmet les prix pour elle suffit, comme dans `CommunityLib::getMembers()`, dont la lecture
	 * compterait en plus les prix de toutes les fermes du réseau.
	 *
	 * S'y ajoutent les fermes arrêtées dans l'une de `$cCollect` et qui n'ont plus aucun
	 * rattachement au groupe, marquées `affiliated` à FALSE : la collecte se lit sur ses fermes
	 * arrêtées, et le membre la retrouve avec sa réponse. Un retrait efface le rattachement, et avec
	 * lui le compte qui l'avait fait : la ferme se rend à qui la gère.
	 *
	 * Gérer une ferme (`manageable`) est le droit que demande sa propre page des prix (`Structure::canManage()`) : la page
	 * d'une collecte lui en montre les prix.
	 */
	public static function getStructuresUser(\structure\Structure $eStructureCommunity, \user\User $eUser, \Collection $cCollect = new \Collection()): \Collection {

		$structuresManaged = self::getStructuresManaged($eUser);

		$structures = array_unique(array_merge(
			\structure\AffiliationLib::getByUser($eUser, $eStructureCommunity)->getKeys(),
			$structuresManaged
		));

		$cStructure = ($structures === []) ? new \Collection() : self::getStructuresAffiliated($eStructureCommunity, $structures);

		foreach($cStructure as $eStructureProducer) {
			$eStructureProducer['manageable'] = in_array($eStructureProducer['id'], $structuresManaged, TRUE);
		}

		$structuresArrested = [];

		foreach($cCollect as $eCollect) {
			$structuresArrested += $eCollect['arrested'];
		}

		$structuresDeparted = array_diff(
			array_intersect(array_keys($structuresArrested), $structuresManaged),
			$cStructure->getIds()
		);

		if($structuresDeparted === []) {
			return $cStructure;
		}

		$cStructureDeparted = \structure\Structure::model()
			->select(['id', 'name', 'legalPostcode', 'legalCountry' => ['code']])
			->whereId('IN', $structuresDeparted)
			->getCollection(index: 'id');

		foreach($cStructureDeparted as $eStructureProducer) {

			$eStructureProducer['department'] = self::getDepartment($eStructureProducer['legalCountry'], $eStructureProducer['legalPostcode']);
			$eStructureProducer['contributes'] = FALSE;
			$eStructureProducer['contributesQuotation'] = FALSE;
			$eStructureProducer['affiliated'] = FALSE;
			$eStructureProducer['manageable'] = TRUE;

			$cStructure[$eStructureProducer['id']] = $eStructureProducer;

		}

		return $cStructure->sort('name');

	}

	private static function getStructuresAffiliated(\structure\Structure $eStructureCommunity, array $structures): \Collection {

		$cAffiliation = \structure\Affiliation::model()
			->select([
				'structureProducer' => ['name', 'type', 'producerType', 'isLegal', 'verifiedCountry', 'legalPostcode', 'legalCountry' => ['code']],
				'contributes' => new \Sql('MAX(contributesQuotation)', 'bool'),
			])
			->whereStructureCommunity($eStructureCommunity)
			->whereStructureProducer('IN', $structures)
			->group(['structureProducer'])
			->getCollection();

		$cStructure = new \Collection();

		foreach($cAffiliation as $eAffiliation) {

			$eStructureProducer = $eAffiliation['structureProducer'];
			$eStructureProducer['department'] = self::getDepartment($eStructureProducer['legalCountry'], $eStructureProducer['legalPostcode']);
			$eStructureProducer['contributes'] = $eAffiliation['contributes'];
			$eStructureProducer['affiliated'] = TRUE;
			$eStructureProducer['manageable'] = FALSE;

			$cStructure[$eStructureProducer['id']] = $eStructureProducer;

		}

		CommunityLib::fillContributes($cStructure);

		return $cStructure->sort('name');

	}

	/**
	 * Pose sur chaque collecte les fermes du lecteur (`getStructuresUser()`), chacune avec sa
	 * place dans le périmètre et sa réponse : c'est ce que la carte, le rang et la page d'une
	 * collecte disent au membre.
	 *
	 * Une copie par collecte : `applyScope()` rend la collection reçue telle quelle quand la
	 * collecte n'a pas de périmètre, et les valeurs posées sur une ferme partagée seraient
	 * celles de la dernière collecte lue. Seule la date de réponse est lue, sans les décomptes de
	 * prix que fait `addAnswers()` et que le membre ne voit pas.
	 *
	 * Une ferme sortie du groupe ne compte que dans les collectes qui l'ont arrêtée : les autres
	 * ne l'attendent pas et ne l'ont jamais attendue.
	 */
	public static function fillAnswersUser(\Collection $cCollect, \Collection $cStructureUser): void {

		foreach($cCollect as $eCollect) {

			$cStructure = $cStructureUser->find(fn(\structure\Structure $eStructureProducer) => (
				$eStructureProducer['affiliated'] or
				($eCollect->isArrested() and array_key_exists($eStructureProducer['id'], $eCollect['arrested']))
			));

			[$cStructureScope] = self::applyScope($eCollect, $cStructure, new \Collection(), new \Collection());

			self::fillCounted($eCollect, $cStructure, self::getAnswersReader($eCollect, $cStructure));

			foreach($cStructure as $eStructureProducer) {
				$eStructureProducer['scoped'] = $cStructureScope->offsetExists($eStructureProducer['id']);
				$eStructureProducer['excluded'] = in_array($eStructureProducer['id'], $eCollect['excluded']['structure'], TRUE);
			}

			$eCollect['cStructureUser'] = $cStructure;

			// Seule une ferme du périmètre qui transmet ses prix au réseau, et peut les saisir, est
			// attendue (`CommunityLib::fillContributes()`) : les autres n'ont reçu aucune demande,
			// et leur silence n'est pas une absence de réponse. Celle qui a répondu sans qu'on l'attende
			// compte aussi (`CommunityLib::isCounted()`).
			$eCollect['cStructureConcerned'] = $cStructure->find(fn(\structure\Structure $eStructureProducer) => ($eStructureProducer['scoped'] and $eStructureProducer['counted']));
			$eCollect['cStructureAwaited'] = $eCollect->isOpen() ?
				$eCollect['cStructureConcerned']->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['answered'] === FALSE) :
				new \Collection();

			$eCollect['userAnswers'] = [
				'scoped' => $cStructure->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['scoped'])->count(),
				'concerned' => $eCollect['cStructureConcerned']->count(),
				'stopped' => $cStructure->find(fn(\structure\Structure $eStructureProducer) => ($eStructureProducer['scoped'] and $eStructureProducer['contributesQuotation'] === FALSE))->count(),
				'answered' => $eCollect['cStructureConcerned']->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['answered'])->count(),
				'automatic' => $eCollect['cStructureConcerned']->find(fn(\structure\Structure $eStructureProducer) => ($eStructureProducer['answered'] and $eStructureProducer['answeredAutomatic']))->count(),
			];

		}

	}

	/**
	 * Pose sur chaque collecte `toFill`, si elle attend quelque chose du lecteur, et sur les collectes ouvertes ce qui les
	 * empêche de demander un prix (`ResponseLib::fillMissing()`).
	 *
	 * Une collecte l'attend tant qu'une ferme du réseau qu'il gère n'a pas répondu. Sans ferme dans le réseau, elle
	 * attend celle qu'il y ferait entrer en répondant, ou une réponse sans ferme, une seule
	 * (`CollectResponseLib::fillAnsweredByEmail()`). Une ferme qui a arrêté de transmettre ses prix n'est pas attendue, ni
	 * un membre de l'équipe du réseau qui n'a pas de ferme.
	 */
	private static function fillToFill(\structure\Structure $eStructureCommunity, \user\User $eUser, \Collection $cCollect): void {

		$cStructure = self::getStructuresReader($eStructureCommunity, $eUser);

		$isStaff = ($cStructure->empty() and \structure\MemberLib::getByUserAndStructure($eUser, $eStructureCommunity)->isStaff());
		$hasAffiliated = $cStructure->contains(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['sharing'] !== self::SHARING_NONE);

		CollectResponseLib::fillAnsweredByEmail($eStructureCommunity, $eUser, $cCollect);

		foreach($cCollect as $eCollect) {

			$eCollect['toFill'] = FALSE;

			if($eCollect->isOpen() === FALSE) {
				continue;
			}

			ResponseLib::fillMissing($eStructureCommunity, $eCollect);

			if($eCollect['missing'] !== NULL) {
				continue;
			}

			if($cStructure->empty()) {
				$eCollect['toFill'] = ($isStaff === FALSE and $eCollect['answeredByEmail'] === FALSE);
				continue;
			}

			[$cStructureResponse] = self::splitStructures($eStructureCommunity, $eUser, $eCollect, $cStructure);

			$eCollect['toFill'] = $cStructureResponse->contains(fn(\structure\Structure $eStructureProducer) => (
				$eStructureProducer['answered'] === FALSE and
				$eStructureProducer['sharing'] === ($hasAffiliated ? self::SHARING_ACTIVE : self::SHARING_NONE)
			));

		}

	}

	/**
	 * La collecte qui attend encore quelque chose du lecteur une fois qu'il a répondu à `$eCollect`, celle qui finit la
	 * première, vide quand aucune ne l'attend.
	 */
	public static function getNextToFill(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect): Collect {

		$cCollect = self::getOpens(self::getByCommunity($eStructureCommunity));

		self::fillToFill($eStructureCommunity, $eUser, $cCollect);

		return $cCollect->find(fn(Collect $eCollectOpen) => ($eCollectOpen['toFill'] and $eCollectOpen->is($eCollect) === FALSE), limit: 1, default: new Collect());

	}

	/**
	 * Les fermes que le lecteur gère et qui transmettent leurs prix au réseau, que leur production se relève ou non : une
	 * ferme qui a retiré son dernier atelier coté garde de quoi arrêter.
	 */
	public static function getStructuresTransmitting(\structure\Structure $eStructureCommunity, \user\User $eUser): \Collection {

		return self::getStructuresUser($eStructureCommunity, $eUser)->find(fn(\structure\Structure $eStructureProducer) => (
			$eStructureProducer['manageable'] and
			$eStructureProducer['contributesQuotation']
		));

	}

	/**
	 * Pose sur chaque groupe de la ferme la collecte ouverte qui attend encore ses prix, celle qui
	 * finit la première, vide quand aucune ne l'attend : l'écran de saisie le lui dit sur la carte
	 * du groupe. Une ferme est attendue comme sur la carte de la collecte (`fillAnswersUser()`) :
	 * dans le périmètre, contributrice, sans réponse à cette collecte (`getAnswersReader()`). Un groupe
	 * dont les relevés sont coupés n'attend rien, même s'il garde des collectes ouvertes.
	 *
	 * `$cQuotation` porte les cotations de l'écran : une collecte qui n'en demande aucune ne s'y annonce pas, la ferme
	 * confirmerait ses prix sans y répondre. Elle reste à remplir dans la liste du réseau, dont la grille porte les siennes.
	 */
	public static function fillAwaited(\structure\Structure $eStructure, \Collection $cStructureCommunity, \Collection $cQuotation): void {

		foreach($cStructureCommunity as $eStructureCommunity) {

			$eStructureCommunity['eCollectAwaited'] = new Collect();

			if(
				$eStructureCommunity['contributes'] === FALSE or
				$eStructureCommunity->acceptGroupQuotation() === FALSE
			) {
				continue;
			}

			$cCollect = self::getOpens(self::getByCommunity($eStructureCommunity));

			if($cCollect->empty()) {
				continue;
			}

			self::fillAnswersUser($cCollect, self::getStructuresAffiliated($eStructureCommunity, [$eStructure['id']]));

			$eStructureCommunity['eCollectAwaited'] = $cCollect->find(fn(Collect $eCollect) => (
				$eCollect['cStructureAwaited']->notEmpty() and
				ResponseLib::isAsking($eStructureCommunity, $eCollect, $cQuotation)
			), limit: 1, default: new Collect());

		}

	}

	/**
	 * La ferme du lecteur sur laquelle se mesure sa position dans les prix d'une collecte.
	 *
	 * Seule une ferme attendue par la collecte a pu nourrir ces prix : la première qui a répondu
	 * par nom, sinon la première par nom.
	 */
	public static function getStructureOwn(Collect $eCollect): \structure\Structure {

		$cStructure = $eCollect['cStructureConcerned']->sort('name');

		$cStructureAnswered = $cStructure->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['answered']);

		if($cStructureAnswered->notEmpty()) {
			return $cStructureAnswered->first();
		}

		return $cStructure->empty() ? new \structure\Structure() : $cStructure->first();

	}

	/**
	 * La ferme vers la saisie de laquelle mène l'invitation à transmettre ses prix, vide quand le
	 * lecteur n'en a aucune.
	 *
	 * Elle passe les deux portes de la page de ses prix, `Structure::canManage()` et
	 * `Structure::acceptQuotation()`, lues par `getStructuresUser()` : une autre mènerait le
	 * lecteur à un refus. Elle est encore rattachée au groupe, seul lien que lit le droit au
	 * détail des prix (`contributesQuotation`) : les prix d'une ferme sortie ne le rouvrent pas.
	 * Celle de la position passe devant (`eStructureOwn`), puis une ferme qui transmet déjà ses
	 * prix au groupe, à qui ne manque que de les saisir, puis la première par nom.
	 */
	public static function getStructureInput(Collect $eCollect): \structure\Structure {

		// `affiliated` d'abord : une ferme sortie du groupe n'a pas de contribution à lire
		// (`getStructuresUser()`), donc pas de `quotable`.
		$cStructure = $eCollect['cStructureUser']->find(fn(\structure\Structure $eStructureProducer) => (
			$eStructureProducer['affiliated'] and
			$eStructureProducer['manageable'] and
			$eStructureProducer['quotable']
		));

		$eStructureOwn = $eCollect['eStructureOwn'];

		if($eStructureOwn->notEmpty() and $cStructure->offsetExists($eStructureOwn['id'])) {
			return $eStructureOwn;
		}

		if($cStructure->empty()) {
			return new \structure\Structure();
		}

		return $cStructure->find(fn(\structure\Structure $eStructureProducer) => $eStructureProducer['contributes'], limit: 1, default: $cStructure->first());

	}

	// Ce qu'une réponse change au partage de la ferme avec le réseau : rien, la reprise d'une contribution arrêtée, ou
	// son entrée dans le réseau. La page le dit au-dessus de son bouton, et l'envoi le confirme (`ResponseLib::answerStructure()`).
	const SHARING_ACTIVE = 'active';
	const SHARING_STOPPED = 'stopped';
	const SHARING_NONE = 'none';

	/**
	 * Les fermes du lecteur face à une collecte ouverte, en trois listes :
	 * - celles au nom desquelles il répond, dans l'ordre où la page les propose : une ferme qui a déjà répondu, puis une
	 *   ferme du réseau, puis une ferme qui y entrerait en répondant ;
	 * - celles du réseau dont il est membre sans les administrer, et qu'une réponse sans compte compterait deux fois ;
	 * - celles qu'il administre et que la collecte ne demande pas.
	 *
	 * Une ferme qui n'a pas encore dit où elle est, ou son mode de production, le dira en répondant (`missing`,
	 * `ResponseLib::getMissing()`) : la collecte la demande tant qu'elle ne l'a pas dit, et `scoped` porte le jugement
	 * sans cette tolérance, que l'envoi relit une fois ces réponses écrites.
	 *
	 * @return array{0: \Collection, 1: \Collection, 2: \Collection}
	 */
	public static function getStructuresResponse(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect): array {

		if($eCollect->empty() or $eCollect->isOpen() === FALSE) {
			return [new \Collection(), new \Collection(), new \Collection()];
		}

		return self::splitStructures($eStructureCommunity, $eUser, $eCollect, self::getStructuresReader($eStructureCommunity, $eUser));

	}

	/**
	 * Les fermes du lecteur qu'une collecte du réseau peut demander, celles du réseau dont il est membre et celles qu'il y
	 * ferait entrer en répondant.
	 *
	 * Une ferme rattachée par un associé en est aussi : le rattachement est celui de la ferme, pas du compte qui l'a fait.
	 * Une ferme de test, ou d'un pays que les relevés ne couvrent pas, n'en est pas.
	 */
	private static function getStructuresReader(\structure\Structure $eStructureCommunity, \user\User $eUser): \Collection {

		if($eUser->empty()) {
			return new \Collection();
		}

		$cMember = \structure\MemberLib::getByUser($eUser);

		if($cMember->empty()) {
			return new \Collection();
		}

		$cStructure = self::getStructuresAffiliated($eStructureCommunity, $cMember->getKeys());

		foreach($cStructure as $eStructureProducer) {
			$eStructureProducer['manageable'] = $cMember[$eStructureProducer['id']]->isAdmin();
			$eStructureProducer['sharing'] = $eStructureProducer['contributesQuotation'] ? self::SHARING_ACTIVE : self::SHARING_STOPPED;
		}

		if($cMember->offsetExists($eStructureCommunity['id'])) {
			$cStructure->mergeCollection(self::getStructuresShareable($eStructureCommunity, $eUser), reindex: FALSE);
		}

		foreach($cStructure as $eStructureProducer) {
			$eStructureProducer['missing'] = ResponseLib::getMissing($eStructureProducer);
		}

		return $cStructure->find(fn(\structure\Structure $eStructureProducer) => (
			$eStructureProducer['isLegal'] and
			$eStructureProducer->isInstalled() and (
				in_array('legalCountry', $eStructureProducer['missing'], TRUE) or
				QuotationSetting::getCountry($eStructureProducer['legalCountry']->notEmpty() ? $eStructureProducer['legalCountry']['code'] : NULL) !== NULL
			)
		));

	}

	/**
	 * Les fermes du lecteur (`getStructuresReader()`) dans les trois listes de `getStructuresResponse()`. Chacune porte sa
	 * réponse, `answered` et `answeredAt`, que seule une ferme qui transmet ses prix au réseau peut avoir, et `confirmed`,
	 * qui reste vrai de celle qui a vidé sa grille.
	 */
	private static function splitStructures(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, \Collection $cStructure): array {

		if($cStructure->empty()) {
			return [new \Collection(), new \Collection(), new \Collection()];
		}

		self::fillScoped($eStructureCommunity, $eUser, $eCollect, $cStructure);

		$answers = self::getAnswersReader($eCollect, $cStructure);

		foreach($cStructure as $eStructureProducer) {

			$eStructureProducer['confirmed'] = $answers[$eStructureProducer['id']]['confirmed'];
			$eStructureProducer['answeredAt'] = ($eStructureProducer['sharing'] === self::SHARING_ACTIVE) ? $answers[$eStructureProducer['id']]['answeredAt'] : NULL;
			$eStructureProducer['answered'] = ($eStructureProducer['answeredAt'] !== NULL);

			$eStructureProducer['rank'] = $eStructureProducer['answered'] ? 0 : match($eStructureProducer['sharing']) {
				self::SHARING_ACTIVE => 1,
				self::SHARING_STOPPED => 2,
				self::SHARING_NONE => 3,
			};

		}

		$cStructure->sort(['rank' => SORT_ASC, 'name' => SORT_ASC]);

		return [
			$cStructure->find(fn(\structure\Structure $eStructureProducer) => ($eStructureProducer['manageable'] and $eStructureProducer['asked'])),
			$cStructure->find(fn(\structure\Structure $eStructureProducer) => (
				$eStructureProducer['manageable'] === FALSE and
				$eStructureProducer['asked'] and
				$eStructureProducer['sharing'] === self::SHARING_ACTIVE
			)),
			$cStructure->find(fn(\structure\Structure $eStructureProducer) => ($eStructureProducer['manageable'] and $eStructureProducer['asked'] === FALSE)),
		];

	}

	/**
	 * Les fermes que le lecteur, membre du réseau, y ferait entrer en répondant.
	 */
	private static function getStructuresShareable(\structure\Structure $eStructureCommunity, \user\User $eUser): \Collection {

		$cStructure = \structure\StructureLib::getShareableByUser($eUser, $eStructureCommunity);
		$cCountry = \user\CountryLib::getAll();

		foreach($cStructure as $eStructureProducer) {

			if($eStructureProducer['legalCountry']->notEmpty()) {
				$eStructureProducer['legalCountry'] = $cCountry[$eStructureProducer['legalCountry']['id']];
			}

			$eStructureProducer['department'] = self::getDepartment($eStructureProducer['legalCountry'], $eStructureProducer['legalPostcode']);
			$eStructureProducer['contributes'] = TRUE;
			$eStructureProducer['manageable'] = TRUE;
			$eStructureProducer['sharing'] = self::SHARING_NONE;

		}

		CommunityLib::fillContributes($cStructure);

		return $cStructure;

	}

	/**
	 * Pose `scoped`, si la ferme est dans le périmètre de la collecte, et `asked`, qui lui laisse le bénéfice de ce
	 * qu'elle n'a pas encore dit.
	 */
	private static function fillScoped(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, \Collection $cStructure): void {

		$cAffiliation = new \Collection();

		// Un sous-groupe se lit sur les rattachements : une ferme qui entrerait dans le réseau y est jugée comme si le
		// lecteur l'avait déjà rattachée
		if($eCollect['cSection']->notEmpty()) {

			$cAffiliation = \structure\AffiliationLib::getByCommunity($eStructureCommunity);

			foreach($cStructure as $eStructureProducer) {

				if($eStructureProducer['sharing'] === self::SHARING_NONE) {
					$cAffiliation[] = new \structure\Affiliation([
						'user' => $eUser,
						'structureProducer' => $eStructureProducer,
					]);
				}

			}

		}

		[$cStructureScope] = self::applyScope($eCollect, $cStructure, new \Collection(), new \Collection(), $cAffiliation);

		foreach($cStructure as $eStructureProducer) {

			$eStructureProducer['scoped'] = $cStructureScope->offsetExists($eStructureProducer['id']);
			$eStructureProducer['asked'] = $eStructureProducer['scoped'];

			if($eStructureProducer['scoped'] or $eStructureProducer['missing'] === []) {
				continue;
			}

			$eCollectKnown = clone $eCollect;

			if($eStructureProducer['department'] === NULL and array_intersect(['legalCountry', 'legalPostcode'], $eStructureProducer['missing']) !== []) {
				$eCollectKnown['departments'] = [];
			}

			if(in_array('organic', $eStructureProducer['missing'], TRUE)) {
				$eCollectKnown['organic'] = Collect::ALL;
			}

			[$cStructureKnown] = self::applyScope($eCollectKnown, new \Collection([$eStructureProducer['id'] => $eStructureProducer]), new \Collection(), new \Collection(), $cAffiliation);

			$eStructureProducer['asked'] = $cStructureKnown->notEmpty();

		}

	}

	/**
	 * La ferme au nom de laquelle la page saisit, parmi celles qui peuvent répondre (`getStructuresResponse()`) : celle
	 * que la page nomme, sinon la première.
	 */
	public static function getStructureResponse(\Collection $cStructureResponse, ?int $structure = NULL): \structure\Structure {

		if($cStructureResponse->empty()) {
			return new \structure\Structure();
		}

		$eStructureResponse = ($structure !== NULL and $cStructureResponse->offsetExists($structure)) ?
			$cStructureResponse[$structure] :
			$cStructureResponse->first();

		return \structure\StructureLib::getById($eStructureResponse['id'])
			->merge($eStructureResponse->extracts(['sharing', 'missing', 'answered', 'answeredAt', 'confirmed']));

	}

	/**
	 * Pose sur chaque ferme du lecteur sa réponse à la collecte (`getAnswersReader()`) et `counted`, si elle y compte
	 * (`CommunityLib::isCounted()`). Une ferme arrêtée comptait à la fin de la collecte, et c'est ce moment qui vaut.
	 *
	 * Seuls les prix d'une ferme sans atelier coté qui a répondu décident de quelque chose : les autres ne se comptent
	 * pas, et l'écran du membre n'en dit rien.
	 */
	private static function fillCounted(Collect $eCollect, \Collection $cStructure, array $answers): void {

		foreach($cStructure as $eStructureProducer) {
			$eStructureProducer['answeredAt'] = $answers[$eStructureProducer['id']]['answeredAt'];
			$eStructureProducer['answeredAutomatic'] = $answers[$eStructureProducer['id']]['automatic'];
			$eStructureProducer['answered'] = ($eStructureProducer['answeredAt'] !== NULL);
		}

		if($eCollect->isArrested()) {

			foreach($cStructure as $eStructureProducer) {
				$eStructureProducer['counted'] = array_key_exists($eStructureProducer['id'], $eCollect['arrested']);
			}

			return;

		}

		[, $until] = self::getWindow($eCollect);

		$prices = CommunityLib::countPrices(
			'structure',
			$cStructure->find(fn(\structure\Structure $eStructureProducer) => (
				$eStructureProducer['contributes'] === FALSE and
				$eStructureProducer['contributesQuotation'] and
				$eStructureProducer['answered']
			)),
			$until,
			$eCollect['community'],
			$eCollect
		) + array_fill_keys($cStructure->getIds(), 0);

		foreach($cStructure as $eStructureProducer) {
			$eStructureProducer['pricesCollect'] = $prices[$eStructureProducer['id']];
			$eStructureProducer['counted'] = CommunityLib::isCounted($eStructureProducer);
		}

	}

	/**
	 * La réponse de chaque ferme telle que qui la gère la lit : confirmée dans la fenêtre (`getAnswersStructure()`), avec au
	 * moins un prix dans la collecte, donné ou confirmé depuis son ouverture tant qu'elle n'est pas arrêtée, à sa date
	 * ensuite.
	 *
	 * Une ferme confirme pour toutes ses collectes à la fois, alors que la grille d'une collecte ne montre que les prix de
	 * ses filières : sans ce prix, répondre à l'une fermerait les autres sans que la ferme les ait vues. `confirmed` rend
	 * la confirmation, qu'il y ait un prix ou non.
	 */
	private static function getAnswersReader(Collect $eCollect, \Collection $cStructure): array {

		$answers = self::getAnswersStructure($eCollect, $cStructure);

		$cStructureConfirmed = $cStructure->find(fn(\structure\Structure $eStructureProducer) => $answers[$eStructureProducer['id']]['answeredAt'] !== NULL);

		if($eCollect->isArrested()) {
			$prices = ResultLib::countOwnByCollect($cStructureConfirmed, $eCollect);
		} else {
			[$from, $until] = self::getWindow($eCollect);
			$prices = CommunityLib::countPrices('structure', $cStructureConfirmed, $until, $eCollect['community'], $eCollect, since: $from);
		}

		foreach($answers as $structure => $answer) {

			$isConfirmed = ($answer['answeredAt'] !== NULL);

			$answers[$structure] = ($isConfirmed and $prices[$structure] === 0) ?
				['answeredAt' => NULL, 'automatic' => FALSE, 'confirmed' => TRUE] :
				$answer + ['confirmed' => $isConfirmed];

		}

		return $answers;

	}

	/**
	 * La réponse de chaque ferme dans la fenêtre de la collecte (`getConfirmations()`). Celle d'une
	 * collecte arrêtée a été relevée à sa fin, sur ses fermes arrêtées : une ferme qui n'en est pas
	 * n'a pas été attendue.
	 */
	private static function getAnswersStructure(Collect $eCollect, \Collection $cStructure): array {

		if($eCollect->isArrested()) {

			$answered = array_fill_keys($cStructure->getIds(), ['answeredAt' => NULL, 'automatic' => FALSE]);

			return array_intersect_key($eCollect['arrested'], $answered) + $answered;

		}

		[$from, $until] = self::getWindow($eCollect);

		return self::getConfirmations($cStructure, $from, $until);

	}

	/**
	 * La réponse de chaque ferme dans la fenêtre, sa date à NULL pour celles qui n'y ont pas confirmé.
	 *
	 * Une réponse est automatique quand aucune confirmation de la fenêtre n'a d'auteur : seul le
	 * suivi automatique les a écrites (`SubmissionLib::confirmQuotation()`), la nuit, ou quand la
	 * ferme allume le suivi d'une cotation ou en change les produits (`SuggestionLib::applyTracking()`).
	 * Une ferme qui a aussi saisi elle-même est datée de sa dernière saisie, et non de la confirmation
	 * automatique qui a suivi (décidé le 2026-11-18).
	 */
	private static function getConfirmations(\Collection $cStructure, string $from, string $until): array {

		$confirmed = array_fill_keys($cStructure->getIds(), ['answeredAt' => NULL, 'automatic' => FALSE]);

		if($cStructure->empty()) {
			return $confirmed;
		}

		$cSubmission = Submission::model()
			->select([
				'structure',
				'confirmedLast' => new \Sql('MAX(confirmedAt)', 'string'),
				'confirmedManual' => new \Sql('MAX(IF(confirmedBy IS NULL, NULL, confirmedAt))', 'string'),
			])
			->whereStructure('IN', $cStructure->getIds())
			->whereConfirmedAt('>=', $from)
			->whereConfirmedAt('<=', $until)
			->group(['structure'])
			->getCollection();

		foreach($cSubmission as $eSubmission) {
			$confirmed[$eSubmission['structure']['id']] = [
				'answeredAt' => $eSubmission['confirmedManual'] ?? $eSubmission['confirmedLast'],
				'automatic' => ($eSubmission['confirmedManual'] === NULL),
			];
		}

		return $confirmed;

	}

}
?>

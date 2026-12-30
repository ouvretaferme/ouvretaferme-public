<?php
namespace quotation;

/**
 * Des prix saisis sans compte, sur la page publique d'un réseau.
 *
 * Une réponse appartient au réseau et non à une ferme : elle n'a ni zone, ni
 * consentement au partage, ni utilisateur. Ses prix n'entrent donc que dans les
 * relevés de ce réseau, et jamais dans la mercuriale générale — c'est
 * `ReferenceLib::getResponseAreas()` qui le tient, en un seul point.
 *
 * ⚠️ Aucun dédoublonnage : deux réponses qui portent le même nom ou la même adresse
 * e-mail restent deux contributeurs, et une ferme qui a déjà un compte peut répondre
 * ici en plus. C'est la décision du 12/09, et c'est pourquoi le réseau doit
 * pouvoir retirer une réponse de ses relevés.
 */
class ResponseLib extends ResponseCrud {

	/**
	 * Les prix de l'étape 1 attendent en session que l'identité de l'étape 2 leur
	 * donne une ligne à qui appartenir.
	 *
	 * Une clé distincte de celle du tunnel public (`ContributeLib::KEY`) : les deux
	 * pages sont ouvertes en même temps sans se parler, et partager la clé ferait
	 * qu'un prix saisi chez un réseau ressortirait dans l'autre tunnel. La clé porte
	 * le réseau pour la même raison, une personne pouvant répondre à deux réseaux.
	 */
	private static function getSessionKey(\structure\Structure $eStructureCommunity): string {
		return 'quotationResponse'.$eStructureCommunity['id'];
	}

	public static function getPending(\structure\Structure $eStructureCommunity): array {

		$key = self::getSessionKey($eStructureCommunity);

		if(\session\SessionLib::exists($key) === FALSE) {
			return [];
		}

		return \session\SessionLib::get($key);

	}

	/**
	 * Seuls les prix renseignés d'une cotation proposée entrent en session : le POST est
	 * libre, et des clés inventées suffisaient à dépasser la taille que le cadriciel
	 * accorde à une session (`SessionLib::write()` lève au-delà), en 500.
	 *
	 * Une case vidée y entre quand elle porte un prix en cours de la ferme (`$pricesOpen`), que l'envoi doit retirer.
	 */
	public static function setPending(\structure\Structure $eStructureCommunity, \Collection $cQuotation, array $input, array $pricesOpen = []): void {

		$prices = array_filter(
			self::getGridPrices($cQuotation, $input),
			fn(string $price, string $key) => ($price !== '' or array_key_exists($key, $pricesOpen)),
			ARRAY_FILTER_USE_BOTH
		);

		\session\SessionLib::set(self::getSessionKey($eStructureCommunity), $prices);

		// Une grille envoyée de nouveau pose d'autres prix en attente, qu'une seule réponse
		// pourra prendre à leur tour.
		self::releasePending($eStructureCommunity);

	}

	/**
	 * Les prix postés, réduits à ce qu'une grille peut envoyer : une valeur texte par clé.
	 *
	 * Le POST est libre, `price` peut arriver en chaîne et chaque valeur en tableau ;
	 * lus tels quels, ils lèvent un avertissement PHP au lieu d'être ignorés.
	 */
	private static function getPriceInput(array $input): array {

		if(array_key_exists('price', $input) === FALSE or is_array($input['price']) === FALSE) {
			return [];
		}

		return array_filter($input['price'], fn($value) => is_string($value));

	}

	/**
	 * Les cases de la grille que l'envoi porte, vidées comprises.
	 */
	private static function getGridPrices(\Collection $cQuotation, array $input): array {

		$keys = [];

		foreach($cQuotation as $eQuotation) {
			$keys[$eQuotation['id'].'_'.Suggestion::PRIVATE] = TRUE;
			$keys[$eQuotation['id'].'_'.Suggestion::PRO] = TRUE;
		}

		return array_intersect_key(self::getPriceInput($input), $keys);

	}

	/**
	 * Les prix en attente, sans les cases vidées.
	 */
	public static function countPending(\structure\Structure $eStructureCommunity): int {
		return count(array_filter(self::getPending($eStructureCommunity), fn(string $price) => $price !== ''));
	}

	public static function clearPending(\structure\Structure $eStructureCommunity): void {
		\session\SessionLib::delete(self::getSessionKey($eStructureCommunity));
	}

	/**
	 * Le temps pendant lequel des prix en attente, une fois pris, refusent un second envoi.
	 * La session ne s'écrit qu'à la fin de la requête qui les a pris : une requête partie
	 * avant elle les lit encore. Une requête dure bien moins, et `setPending()` libère avant.
	 */
	const PENDING_TAKEN_TIMEOUT = 600;

	private static function getPendingTakenKey(\structure\Structure $eStructureCommunity): string {
		return 'quotation-response-pending-'.session_id().'-'.$eStructureCommunity['id'];
	}

	/**
	 * Réserve les prix en attente à une seule réponse. Ils vivent dans la session, que
	 * personne ne verrouille : deux envois simultanés de « Votre ferme » les liraient tous
	 * deux et créeraient deux réponses aux mêmes prix. Le premier qui les prend les garde,
	 * le second reçoit FALSE. Rendus par `releasePending()` si l'écriture échoue.
	 */
	public static function takePending(\structure\Structure $eStructureCommunity): bool {
		return \Cache::redis()->add(self::getPendingTakenKey($eStructureCommunity), 1, self::PENDING_TAKEN_TIMEOUT);
	}

	public static function releasePending(\structure\Structure $eStructureCommunity): void {
		\Cache::redis()->delete(self::getPendingTakenKey($eStructureCommunity));
	}

	/**
	 * Ce que la deuxième étape du tunnel construit.
	 *
	 * `community` vient de la route, `invitation` du jeton, `token` et `status` du
	 * Lib : aucune des quatre ne se poste. L'identité ne se modifie pas une fois
	 * enregistrée, d'où l'absence de liste de modification.
	 */
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'email', 'legalPostcode', 'legalCountry', 'organic'];
	}

	/**
	 * Le jeton est posé ici et non par l'appelant : c'est la seule écriture, et un
	 * lien de retour absent laisserait une réponse sans moyen d'être corrigée.
	 */
	public static function create(Response $e): void {

		$e['token'] ??= $e->getNewToken();

		parent::create($e);

	}

	/**
	 * La réponse d'un lien personnel, **quel que soit son statut**.
	 *
	 * Retirée, elle est retrouvée et réactivée plutôt que doublée : `UNIQUE
	 * ["invitation"]` refuserait la seconde, et sans message. Rend un élément vide
	 * quand l'invitation n'a pas encore servi.
	 */
	public static function getByInvitation(Invitation $eInvitation): Response {

		if($eInvitation->empty()) {
			return new Response();
		}

		return Response::model()
			->select(self::getSelectionWithCountry())
			->whereInvitation($eInvitation)
			->get();

	}

	/**
	 * La réponse d'un lien de retour, même règle et même raison.
	 */
	public static function getByToken(string $token): Response {

		return Response::model()
			->select(self::getSelectionWithCountry())
			->whereToken($token)
			->get();

	}

	/**
	 * Le code du pays en plus de la sélection courante : le département d'une réponse se lit sur
	 * le couple pays et code postal, et `Response::getSelection()` ne charge le pays que par sa
	 * clé étrangère, donc sans aucune de ses colonnes.
	 */
	private static function getSelectionWithCountry(): array {

		$select = Response::getSelection();
		$select['legalCountry'] = ['code'];

		return $select;

	}

	/**
	 * Les réponses que le réseau compte, sans celles qu'il a retirées.
	 *
	 * Le filtre sur le statut est celui de `CommunityLib::getCatalog()` : une ligne
	 * retirée reste en base pour que les arrêtés qui la portent gardent un sens, et
	 * elle disparaît de l'écran.
	 */
	public static function getByCommunity(\structure\Structure $eStructureCommunity): \Collection {

		$cResponse = Response::model()
			->select(self::getSelectionWithCountry())
			->whereCommunity($eStructureCommunity)
			->whereStatus(Response::ACTIVE)
			->sort(['createdAt' => SORT_DESC])
			->getCollection(index: 'id');

		// Le compte des prix ouverts est posé ici, jamais lu sous garde par l'écran : une
		// réponse qui n'a rien saisi en porte zéro, elle n'en manque pas la propriété.
		// Le département se lit sur le couple pays et code postal, comme pour une ferme
		// rattachée : un code postal belge n'en a pas.
		foreach($cResponse as $eResponse) {
			$eResponse['prices'] = 0;
			$eResponse['department'] = QuotationSetting::getAreaDepartment($eResponse['legalCountry']->notEmpty() ? $eResponse['legalCountry']['code'] : NULL, $eResponse['legalPostcode']);
		}

		if($cResponse->empty()) {
			return $cResponse;
		}

		$today = \Clock::date();

		$cSuggestion = Suggestion::model()
			->select([
				'response',
				'prices' => new \Sql('COUNT(*)', 'int'),
			])
			->whereResponse('IN', $cResponse->getIds())
			->whereStartsAt('<=', $today)
			->whereEndsAt('>=', $today)
			->group(['response'])
			->getCollection();

		foreach($cSuggestion as $eSuggestion) {
			$cResponse[$eSuggestion['response']['id']]['prices'] = $eSuggestion['prices'];
		}

		// Une réponse ne saisit que sur la grille de son réseau, qui ne propose que les cotations
		// générales et les siennes.
		foreach($cResponse as $eResponse) {
			$eResponse['pricesNetwork'] = $eResponse['prices'];
		}

		return $cResponse;

	}

	/**
	 * Crée la réponse avec l'identité déclarée à la deuxième étape.
	 *
	 * La validation emprunte `ContributeLib::checkStructure()`, qui construit un
	 * élément `structure\Structure` : ce sont les règles du module structure qui
	 * disent ce qu'est un nom ou un code postal recevable, et une page de saisie ne
	 * peut pas accepter ce que l'écran de configuration refuse. Le SIRET n'y entre pas :
	 * un réseau connaît ses fermes et ne le demande pas.
	 *
	 * L'adresse e-mail et le code postal, que le module structure laisse vides, sont
	 * exigés par le schéma de la réponse, dans le même tour que le reste : chaque refus
	 * s'affiche au premier envoi.
	 */
	public static function createIdentity(Response $eResponse, array $input): void {

		$fw = new \FailWatch();

		$structure = ContributeLib::checkStructure($input, ['name', 'legalCountry', 'legalPostcode']);

		$eResponse->build(['email', 'legalPostcode'], $input);

		if(var_filter($input['consent'] ?? NULL, 'bool') === FALSE) {
			Response::fail('consent.accepted');
		}

		$fw->validate();

		// L'étape 2 propose les trois modes de production d'une ferme, et les relevés
		// rangent la conversion avec le bio (`ReferenceLib`, `ResultLib`) : une réponse
		// n'a que les deux segments qui s'agrègent.
		$structure['organic'] = match($structure['organic']) {
			\structure\Structure::YES, \structure\Structure::CONVERSION => Response::YES,
			\structure\Structure::NO => Response::NO,
		};

		$eResponse->build(array_diff(self::getPropertiesCreate(), ['email']), $structure);

		$fw->validate();

		if(self::isThrottled()) {
			Response::fail('throttled');
		}

		$fw->validate();

		self::create($eResponse);

	}

	/**
	 * Chaque réponse sans compte envoie un e-mail à l'adresse saisie, au nom du réseau. Le plafond laisse répondre une
	 * réunion entière depuis la même connexion.
	 */
	const THROTTLE_SCOPE = 'quotation-response-ip';
	const THROTTLE_WINDOW = 3600;
	const THROTTLE_LIMIT_IP = 60;

	private static function isThrottled(): bool {
		return (\user\ThrottleLib::increment(self::THROTTLE_SCOPE, getIp(), self::THROTTLE_WINDOW) > self::THROTTLE_LIMIT_IP);
	}

	/**
	 * Enregistre la réponse d'une ferme sans compte : son identité, et les prix de la grille qui l'attendent en session.
	 * `$eResponse` porte son réseau, et son invitation s'il en vient. Rend FALSE sans rien écrire quand un autre envoi
	 * a déjà pris ces prix.
	 */
	public static function answerPending(\structure\Structure $eStructureCommunity, Response $eResponse, Collect $eCollect, \Collection $cQuotation, array $input): bool {

		if(self::takePending($eStructureCommunity) === FALSE) {
			return FALSE;
		}

		// La réponse et ses prix ensemble : une réponse restée sans ses prix se retrouverait au nouvel envoi, qui la dirait enregistrée
		Response::model()->beginTransaction();

		// Une identité refusée laisse les prix en attente, que l'envoi corrigé doit pouvoir prendre.
		try {

			self::createIdentity($eResponse, $input);

			// Les prix de l'étape 1 n'avaient personne à qui appartenir : ils l'ont
			// maintenant. La session est vidée dans la foulée, sans quoi un second passage
			// les réécrirait par-dessus une saisie plus récente.
			$prices = self::updatePrices($eResponse, $eCollect, $cQuotation, ['price' => self::getPending($eStructureCommunity)]);

		} catch(\Throwable $e) {
			Response::model()->rollBack();
			self::releasePending($eStructureCommunity);
			throw $e;
		}

		Response::model()->commit();

		self::clearPending($eStructureCommunity);

		self::sendConfirmation($eStructureCommunity, $eResponse, $eCollect, $prices);

		return TRUE;

	}

	/**
	 * Le message de confirmation, à chaque envoi de la grille : sans compte, c'est là que
	 * la personne retrouve son lien de retour. Il nomme la collecte de l'envoi : après sa clôture
	 * il mène au bloc « terminé », et non à la grille d'une autre collecte ouverte entre-temps.
	 */
	public static function sendConfirmation(\structure\Structure $eStructureCommunity, Response $eResponse, Collect $eCollect, int $prices): void {

		$content = new MailUi()->getResponseMail(
			$eStructureCommunity,
			$eCollect,
			$prices,
			ResponseUi::withCollect(ResponseUi::urlResponse($eStructureCommunity->community(), $eResponse['token']), $eCollect),
			TRUE,
			...CommunityMailLib::getCustomized(\mail\CustomizeLib::getByType($eStructureCommunity, CommunityMail::CUSTOMIZE_RESPONSE))
		);

		new \mail\SendLib()
			->setTo($eResponse['email'])
			->setContent(...$content)
			->send();

	}

	/**
	 * Les cotations qu'un réseau propose à ses fermes, avec ce que la réponse a déjà
	 * déclaré.
	 *
	 * Le référentiel de Ouvretaferme plus les cotations propres au réseau, moins celles
	 * qu'il masque, que ses relevés ne lisent pas non plus : une ferme ne doit pas renseigner
	 * un prix qui n'y figurera pas. Moins aussi celles des filières qu'il a désactivées.
	 *
	 * Les deux propriétés de prix sont posées sur chaque cotation, vides comprises :
	 * l'UI les lit sans garde, et un défaut posé ici vaut mieux qu'un `??` chez elle.
	 *
	 * Les bornes de l'avertissement de saisie aussi, par `SuggestionLib::addGuards()`, comme
	 * au tunnel public : la grille est la même et les lit sur chaque cotation.
	 *
	 * Une collecte qui borne des filières ne demande que les leurs, même désactivées depuis : la
	 * ferme qu'elle appelle ne doit pas avoir à relire tout le catalogue pour trouver ce qu'on
	 * lui demande.
	 */
	public static function getQuotations(\structure\Structure $eStructureCommunity, Response $eResponse, Collect $eCollect = new Collect()): \Collection {

		$select = Quotation::getSelection();
		$select['plant'] = ['id', 'name', 'fqn'];
		$select['unit'] = ['id', 'short', 'singular'];
		// `community` sur la filière et non seulement son nom : c'est lui que lit le tri
		// par espèce, qui range les filières d'un groupe après celles de Ouvretaferme.
		$select['sector'] = ['name', 'position', 'community', 'production'];

		$cSuggestion = self::getSuggestions($eResponse);
		$month = (int)\Clock::format('n');
		$cQuotation = new \Collection();

		foreach(self::getActives($eStructureCommunity, $eCollect, $select) as $eQuotation) {

			// Hors saison, une cotation ne se demande pas : le prix saisi n'entrerait
			// dans aucun arrêté, l'agrégation écartant ce qui est hors saison.
			if(in_array($month, $eQuotation['seasonMonths'], TRUE) === FALSE) {
				continue;
			}

			foreach([Suggestion::PRIVATE => 'eQuotationSuggestionPrivate', Suggestion::PRO => 'eQuotationSuggestionPro'] as $type => $propertySuggestion) {
				$eQuotation[$propertySuggestion] = $cSuggestion[$eQuotation['id'].'|'.$type] ?? new Suggestion();
			}

			$cQuotation[$eQuotation['id']] = $eQuotation;

		}

		SuggestionLib::addGuards($cQuotation);

		return SuggestionLib::sortByPlant($cQuotation);

	}

	/**
	 * Une collecte demande-t-elle aujourd'hui le prix d'une de ces cotations ? Même lecture que sa grille (`getQuotations()`).
	 */
	public static function isAsking(\structure\Structure $eStructureCommunity, Collect $eCollect, \Collection $cQuotation): bool {

		$month = (int)\Clock::format('n');

		return self::getActives($eStructureCommunity, $eCollect, ['id', 'community', 'seasonMonths'])
			->contains(fn(Quotation $eQuotation) => (
				$cQuotation->offsetExists($eQuotation['id']) and
				in_array($month, $eQuotation['seasonMonths'], TRUE)
			));

	}

	/**
	 * Pose sur la collecte ce qui l'empêche de demander un prix aujourd'hui, `NULL` quand elle en demande
	 * au moins un : la question lit les cotations de la grille (`getQuotations()`), pour qu'aucun e-mail
	 * n'appelle une ferme sur une page qui n'a rien à lui demander.
	 *
	 * `missingUntil` porte alors le premier mois où une de ses cotations revient de saison.
	 */
	public static function fillMissing(\structure\Structure $eStructureCommunity, Collect $eCollect): void {

		$eCollect['missing'] = NULL;
		$eCollect['missingUntil'] = NULL;

		$cQuotation = self::getActives($eStructureCommunity, $eCollect, ['id', 'community', 'seasonMonths']);

		if($cQuotation->empty()) {

			$eCollect['missing'] = ($eCollect['cSector']->empty() and SectorLib::getByCommunity($eStructureCommunity)->empty()) ?
				Collect::MISSING_SECTOR :
				Collect::MISSING_QUOTATION;

			return;

		}

		$months = array_merge(...array_values($cQuotation->getColumn('seasonMonths')));
		$month = (int)\Clock::format('n');

		if(in_array($month, $months, TRUE)) {
			return;
		}

		$eCollect['missing'] = Collect::MISSING_SEASON;
		$eCollect['missingUntil'] = min(array_filter($months, fn(int $value) => $value > $month) ?: $months);

	}

	/**
	 * Refuse d'écrire aux fermes pour une collecte qui n'a aucun prix à leur demander, relu sous le verrou
	 * de l'envoi : une filière ou une cotation a pu être désactivée depuis que la page est ouverte.
	 */
	public static function checkAsk(\structure\Structure $eStructureCommunity, Collect $eCollect): bool {

		self::fillMissing($eStructureCommunity, $eCollect);

		if($eCollect->acceptAsk()) {
			return TRUE;
		}

		Collect::fail('missing', ['eCollect' => $eCollect]);

		return FALSE;

	}

	/**
	 * Les cotations actives dans les filières d'une collecte, avec la saison qu'elles ont pour le réseau.
	 */
	private static function getActives(\structure\Structure $eStructureCommunity, Collect $eCollect, array $select): \Collection {

		$exclusions = CommunityLib::getExclusions($eStructureCommunity);
		$sectors = $eCollect->empty() ? [] : $eCollect['cSector']->getIds();

		// Une collecte ouverte sur toutes les filières n'en enregistre aucune (`CollectLib::buildSectors()`) :
		// rien n'y dit donc que le réseau en a désactivé une.
		$sectorsDisabled = ($sectors === []) ? array_keys(SectorLib::getExclusions($eStructureCommunity)) : [];

		$cQuotation = Quotation::model()
			->select($select)
			->whereStatus(Quotation::ACTIVE)
			->or(
				fn() => $this->whereCommunity(NULL),
				fn() => $this->whereCommunity($eStructureCommunity)
			)
			->whereSector('IN', $sectors, if: $sectors !== [])
			->whereSector('NOT IN', $sectorsDisabled, if: $sectorsDisabled !== [])
			->getCollection();

		CommunityQuotationLib::applySeasons($eStructureCommunity, $cQuotation);

		return $cQuotation->find(fn(Quotation $eQuotation) => array_key_exists($eQuotation['id'], $exclusions) === FALSE);

	}

	/**
	 * Le dernier prix ouvert de la réponse pour chaque cotation et circuit.
	 *
	 * Le plus récent l'emporte : la table est temporelle, une correction ferme la ligne
	 * précédente et en ouvre une autre.
	 *
	 * Un prix périmé de lui-même est repris tel quel : c'est la ferme relancée parce que
	 * ses prix ont expiré qui ouvre ce lien, et sa grille lui rend ce qu'elle avait
	 * déclaré. Un prix que la ferme a vidé, lui, n'est pas repris : sa dernière ligne a
	 * été close par la correction, et la reprendre le recréerait au « Confirmer » suivant.
	 */
	private static function getSuggestions(Response $eResponse): array {

		$suggestions = array_map(fn(array $suggestionsCase) => $suggestionsCase[array_key_last($suggestionsCase)], self::getSuggestionsByCase($eResponse));

		return array_filter($suggestions, fn(Suggestion $eSuggestion) => SuggestionLib::isClosedByCorrection($eSuggestion) === FALSE);

	}

	/**
	 * Toutes les lignes de la réponse pour chaque cotation et circuit, de la plus ancienne
	 * à la plus récente.
	 */
	private static function getSuggestionsByCase(Response $eResponse): array {

		if($eResponse->empty()) {
			return [];
		}

		$cSuggestion = Suggestion::model()
			->select(['id', 'quotation', 'type', 'price', 'startsAt', 'endsAt', 'updatedAt'])
			->whereResponse($eResponse)
			->sort(['startsAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$suggestions = [];

		foreach($cSuggestion as $eSuggestion) {
			$suggestions[$eSuggestion['quotation']['id'].'|'.$eSuggestion['type']][] = $eSuggestion;
		}

		return $suggestions;

	}

	/**
	 * Les prix repris dans les champs, sous la forme que la grille attend.
	 */
	public static function getPrices(\Collection $cQuotation): array {

		$prices = [];

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE, Suggestion::PRO] as $type) {

				$eSuggestion = $eQuotation[match($type) {
					Suggestion::PRIVATE => 'eQuotationSuggestionPrivate',
					Suggestion::PRO => 'eQuotationSuggestionPro',
				}];

				if($eSuggestion->notEmpty()) {
					$prices[$eQuotation['id'].'_'.$type] = (float)$eSuggestion['price'];
				}

			}

		}

		return $prices;

	}

	/**
	 * Éprouve les prix de l'étape 1 sans rien écrire.
	 *
	 * Ils attendent en session que l'identité leur donne une ligne, mais les refuser
	 * seulement à l'étape suivante renverrait la personne en arrière sur une erreur
	 * qu'on savait déjà. La vérification passe par `build()` sur un élément jetable,
	 * pour que le refus soit exactement celui de l'écriture.
	 *
	 * Le nombre minimal est un réglage du réseau, plafonné par ce que la grille propose :
	 * hors saison, un réseau qui demande dix prix n'a parfois que trois cotations à offrir,
	 * et sa page ne laisserait plus personne répondre.
	 *
	 * Il vaut aussi pour qui a déjà répondu (`$hasPrices`), à une exception : zéro prix. Vider
	 * toute sa grille est la façon de se retirer des relevés (`updatePrices()`), et le minimum
	 * l'interdirait.
	 */
	public static function checkPrices(\structure\Community $eCommunity, \Collection $cQuotation, bool $hasPrices, array $input): void {

		$prices = 0;
		$input = ['price' => self::getPriceInput($input)];

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE, Suggestion::PRO] as $type) {

				$key = $eQuotation['id'].'_'.$type;

				if(($input['price'][$key] ?? '') === '') {
					continue;
				}

				new Suggestion(['quotation' => $eQuotation])->buildIndex(['price'], $input, $key);

				$prices++;

			}

		}

		if($hasPrices and $prices === 0) {
			return;
		}

		// Jamais sous un prix, même sur une grille vide : zéro ne crée rien, et l'étape
		// suivante enregistrerait une réponse vide.
		$minimum = self::getPricesRequired($eCommunity, $cQuotation);

		if($prices < $minimum) {
			\Fail::log($hasPrices ? 'Response::prices.minimumOrEmpty' : 'Response::prices.minimum', [$minimum]);
		}

	}

	/**
	 * Le nombre de prix que la grille exige (`checkPrices()`) : ce que demande le réseau, plafonné par ce qu'elle propose.
	 */
	public static function getPricesRequired(\structure\Community $eCommunity, \Collection $cQuotation): int {
		return max(1, min(self::getPricesMinimum($eCommunity), $cQuotation->count() * 2));
	}

	/**
	 * Un réseau sans ligne `Community` n'a jamais ouvert ses réglages : il demande ce que
	 * le schéma pose par défaut.
	 */
	public static function getPricesMinimum(\structure\Community $eCommunity): int {

		if($eCommunity->empty()) {
			return \structure\Community::model()->getDefaultValue('quotationResponseMinimum');
		}

		return $eCommunity['quotationResponseMinimum'];

	}

	/**
	 * Enregistre les prix d'une réponse, et la rend aux relevés si elle en avait été
	 * retirée et qu'elle y revient avec au moins un prix.
	 *
	 * Une ligne neuve par prix, la précédente close par `SuggestionLib::close()` et non
	 * supprimée : la table est temporelle, exactement comme pour une ferme, et c'est la
	 * même méthode qui décide qu'une correction du jour même ne laisse pas de pierre
	 * tombale. Un champ vidé clôt sans rouvrir, c'est ainsi qu'on retire un prix.
	 * Rend le nombre de prix ouverts.
	 *
	 * Un envoi qui écrit au moins un prix rattache la réponse à `$eCollect`, la collecte dont
	 * elle a ouvert l'adresse (`CollectResponseLib::answer()`) : c'est là, et seulement là,
	 * qu'elle compte comme répondue. Une grille vidée ne rattache rien.
	 *
	 * Tout est construit avant que rien ne s'écrive : une grille dont un seul prix est
	 * refusé n'enregistre aucun des autres, sinon l'écran afficherait l'erreur sur une
	 * saisie déjà à moitié en base.
	 *
	 * Les prix à clore se relisent sous le verrou de la réponse, et non sur la grille
	 * lue par la page : deux envois simultanés fermeraient sinon tous deux le même
	 * prix et en ouvriraient chacun un, laissant deux prix ouverts sur la même case.
	 */
	public static function updatePrices(Response $eResponse, Collect $eCollect, \Collection $cQuotation, array $input): int {

		$fw = new \FailWatch();

		$today = \Clock::date();
		$endsAt = SuggestionLib::getValidUntil();
		$input = ['price' => self::getPriceInput($input)];
		$writes = [];

		foreach($cQuotation as $eQuotation) {

			foreach([Suggestion::PRIVATE, Suggestion::PRO] as $type) {

				$key = $eQuotation['id'].'_'.$type;

				if(($input['price'][$key] ?? '') === '') {
					$writes[] = [$eQuotation, $type, new Suggestion()];
					continue;
				}

				$eSuggestionNew = new Suggestion([
					'response' => $eResponse,
					'quotation' => $eQuotation,
					'type' => $type,
					'startsAt' => $today,
					'endsAt' => $endsAt,
				]);

				// buildIndex() pour le prix seul : il nomme l'erreur price[<cotation>_<circuit>],
				// le nom que la grille donne au data-wrapper de chaque champ de prix, et c'est
				// cette paire qui pose le message sous le champ plutôt que dans le bandeau.
				$eSuggestionNew->buildIndex(['price'], $input, $key);

				$writes[] = [$eQuotation, $type, $eSuggestionNew];

			}

		}

		$fw->validate();

		$saved = 0;

		// Chaque correction ferme une ligne et en ouvre une autre : interrompue entre les
		// deux, la grille garderait des prix fermés sans leur remplaçant.
		Response::model()->beginTransaction();

		// La ligne de la réponse sérialise ses envois, et le verrou se prend avant toute
		// lecture : les prix relus derrière lui sont ceux qu'un envoi concurrent a validés.
		Response::model()
			->select('id')
			->whereId($eResponse)
			->getForUpdate();

		$suggestionsByCase = self::getSuggestionsByCase($eResponse);

		foreach($writes as [$eQuotation, $type, $eSuggestionNew]) {

			// Toutes les lignes encore ouvertes de la case, et non la seule dernière : des envois
			// concurrents d'avant ce verrou ont pu en laisser deux, et la plus ancienne
			// reviendrait dans la grille une fois la plus récente close. Elles se résorbent ainsi
			// au premier envoi, sans reprise de données.
			foreach($suggestionsByCase[$eQuotation['id'].'|'.$type] ?? [] as $eSuggestionOld) {

				if(SuggestionLib::isClosedByCorrection($eSuggestionOld) === FALSE) {
					SuggestionLib::close($eSuggestionOld, $today);
				}

			}

			if($eSuggestionNew->notEmpty()) {
				SuggestionLib::create($eSuggestionNew);
				$saved++;
			}

		}

		// Tout vider date aussi la réponse, « Dernière réponse » disant quand la ferme a agi.
		// Le statut, lui, ne revient qu'avec un prix : une grille vide laisse retirée une
		// réponse que le réseau a retirée.
		if($saved > 0) {
			self::activate($eResponse);
			CollectResponseLib::answer($eCollect, $eResponse);
		} else {
			$eResponse['updatedAt'] = new \Sql('NOW()');
			self::update($eResponse, ['updatedAt']);
		}

		Response::model()->commit();

		return $saved;

	}

	/**
	 * Ce que la ferme n'a pas encore dit et que l'envoi de ses prix écrit avec eux : son pays, présumé tant qu'elle ne
	 * l'a pas confirmé, le code postal qui situe ses prix en France, et le mode de production des ateliers que l'envoi
	 * ouvre à une ferme qui n'en a aucun de coté. Là où l'identité légale ne se règle pas sur place, elle ne se demande
	 * pas (`SuggestionLib::getIdentity()`).
	 */
	public static function getMissing(\structure\Structure $eStructureProducer): array {

		$missing = [];

		if(\structure\StructureSetting::$legalOpen) {

			if($eStructureProducer->isVerifiedCountry() === FALSE) {
				$missing[] = 'legalCountry';
			}

			if(
				($missing !== [] or $eStructureProducer->isFrance()) and
				QuotationSetting::getDepartment($eStructureProducer['legalPostcode']) === NULL
			) {
				$missing[] = 'legalPostcode';
			}

		}

		if($eStructureProducer['quotable'] === FALSE) {
			$missing[] = 'organic';
		}

		return $missing;

	}

	/**
	 * Ce qui se demande à la ferme une fois ses prix connus. Son mode de production s'écrit sur les ateliers que ses prix
	 * ouvrent : quand ils n'en ouvrent aucun, sa réponse ne servirait à rien.
	 */
	public static function getMissingByPrices(\structure\Structure $eStructureProducer, \Collection $cQuotation, array $prices): array {

		if(self::getSectorsOpening($cQuotation, $prices) === []) {
			return array_values(array_diff($eStructureProducer['missing'], ['organic']));
		}

		return $eStructureProducer['missing'];

	}

	/**
	 * Les ateliers du référentiel que ces prix ouvrent, sans doublon : les légumes et les plants ont le même.
	 */
	public static function getProductionsOpening(\Collection $cQuotation, array $prices): \Collection {

		$sectors = self::getSectorsOpening($cQuotation, $prices);
		$cProduction = new \Collection();

		foreach($cQuotation as $eQuotation) {

			$eSector = $eQuotation['sector'];

			if(in_array($eSector['id'], $sectors, TRUE)) {
				$cProduction[$eSector['production']['id']] = $eSector['production'];
			}

		}

		return $cProduction;

	}

	/**
	 * Les filières où un prix est donné et qui ouvrent un atelier. La filière propre à un réseau n'en a pas.
	 */
	private static function getSectorsOpening(\Collection $cQuotation, array $prices): array {

		$sectors = [];

		foreach($cQuotation as $eQuotation) {

			$eSector = $eQuotation['sector'];

			if(
				$eSector['community']->empty() and
				$eSector['production']->notEmpty() and
				(($prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] ?? '') !== '' or ($prices[$eQuotation['id'].'_'.Suggestion::PRO] ?? '') !== '')
			) {
				$sectors[$eSector['id']] = $eSector['id'];
			}

		}

		return array_values($sectors);

	}

	/**
	 * Construit ce qui manque à la ferme depuis l'envoi, sans rien écrire, et rend les propriétés de la ferme à
	 * enregistrer. Le mode de production n'en est pas, il s'écrit sur les ateliers.
	 */
	private static function buildMissing(\structure\Structure $eStructureProducer, array $missing, array $input): array {

		$properties = [];

		if(in_array('legalCountry', $missing, TRUE)) {

			// La ferme confirme son pays en l'envoyant, comme sur sa page de paramétrage (`doUpdateCountry`)
			$properties = ['legalCountry', 'verifiedCountry'];

			$eStructureProducer->build($properties, ['verifiedCountry' => TRUE] + $input);

			$eCountry = \user\CountryLib::getAll()[$eStructureProducer['legalCountry']['id']] ?? new \user\Country();

			if($eCountry->notEmpty() and QuotationSetting::getCountry($eCountry['code']) === NULL) {
				\Fail::log('Contribute::legalCountry.covered');
			}

		}

		if(in_array('legalPostcode', $missing, TRUE) and $eStructureProducer->isFrance()) {
			$properties[] = 'legalPostcode';
			SuggestionLib::buildPostcode($eStructureProducer, $input);
		}

		if(in_array('organic', $missing, TRUE)) {
			$eStructureProducer->build(['organic'], $input);
		}

		return $properties;

	}

	/**
	 * Contrôle les prix d'une ferme par la règle d'une réponse sans compte. Vider sa grille retire ses prix, ce que seule
	 * une ferme qui en a donné au réseau peut vouloir dire.
	 *
	 * Une collecte en bio lit le mode d'une ferme sur ses ateliers : celle qui n'en a aucun en bio, et dont les prix n'en
	 * ouvrent pas, n'a nulle part où le dire. Le refus tombe sur ses prix, avant qu'on lui demande le reste.
	 */
	public static function checkPricesStructure(\structure\Community $eCommunity, Collect $eCollect, \structure\Structure $eStructureProducer, \Collection $cQuotation, array $input): void {

		$prices = array_filter(self::getGridPrices($cQuotation, $input), fn(string $price) => $price !== '');

		if(
			$prices !== [] and
			$eCollect['organic'] === Collect::YES and
			in_array('organic', $eStructureProducer['missing'], TRUE) and
			self::getSectorsOpening($cQuotation, $prices) === [] and
			(ReferenceLib::getOrganic([$eStructureProducer['id']])[$eStructureProducer['id']] ?? NULL) !== Reference::YES
		) {
			Response::fail('productionRequired', [$eStructureProducer]);
			return;
		}

		self::checkPrices(
			$eCommunity,
			$cQuotation,
			(
				$eStructureProducer['sharing'] === CollectLib::SHARING_ACTIVE and
				($eStructureProducer['answered'] or self::getPrices($cQuotation) !== [])
			),
			$input
		);

	}

	/**
	 * Ce qu'une collecte montre à un compte sur la page qui recueille ses prix, celle du public comme celle du membre :
	 * - `cStructureResponse`, `cStructureMember`, `cStructureOutside` : ses fermes (`CollectLib::getStructuresResponse()`),
	 *   dont celle de la page, `eStructureProducer`, que `$structure` nomme ;
	 * - `isStructureClosed` : il n'a que des fermes pour lesquelles il ne peut pas répondre, et aucun formulaire ;
	 * - `cQuotation`, `prices`, `pricesRequired` : la grille, ce qui la remplit et le nombre de prix qu'elle exige ;
	 * - `pending` : les prix qui attendent en session, et `missing`, `cProductionOpening` ce qu'il reste à dire de la ferme.
	 *
	 * `$eCollect` est vide sur un lien personnel : il nomme déjà la réponse qu'il rouvre, `$eResponse`, et aucune ferme ne
	 * répond à sa place. `$eCollectGrid` borne la grille.
	 */
	public static function getScreen(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, Collect $eCollectGrid, Response $eResponse, ?int $structure): array {

		[$cStructureResponse, $cStructureMember, $cStructureOutside] = CollectLib::getStructuresResponse($eStructureCommunity, $eUser, $eCollect);

		$eStructureProducer = CollectLib::getStructureResponse($cStructureResponse, $structure);

		$cQuotation = self::getQuotations($eStructureCommunity, $eResponse, $eCollectGrid);

		$pending = self::getPending($eStructureCommunity);
		$missing = [];

		// La grille est celle du réseau : la ferme y lit aussi les filières qu'elle ne suit pas sur sa page de prix
		if($eStructureProducer->notEmpty()) {
			SuggestionLib::fillOpen($eStructureProducer, $cQuotation);
			$missing = self::getMissingByPrices($eStructureProducer, $cQuotation, $pending);
		}

		// Les prix de la ferme se reprennent sous ceux qu'elle a tapés avant de se connecter, que l'encart du compte
		// promet de lui rendre
		if($eResponse->notEmpty()) {
			$prices = self::getPrices($cQuotation);
		} else if($eStructureProducer->notEmpty()) {
			$prices = $pending + self::getPrices($cQuotation);
		} else {
			$prices = $pending;
		}

		return [
			'cStructureResponse' => $cStructureResponse,
			'cStructureMember' => $cStructureMember,
			'cStructureOutside' => $cStructureOutside,
			'eStructureProducer' => $eStructureProducer,
			'isStructureClosed' => ($eStructureProducer->empty() and ($cStructureMember->notEmpty() or $cStructureOutside->notEmpty())),
			'cQuotation' => $cQuotation,
			'prices' => $prices,
			'pricesRequired' => self::getPricesRequired($eStructureCommunity->community(), $cQuotation),
			'pending' => self::countPending($eStructureCommunity),
			'missing' => $missing,
			'cProductionOpening' => in_array('organic', $missing, TRUE) ? self::getProductionsOpening($cQuotation, $pending) : new \Collection(),
		];

	}

	/**
	 * L'envoi nomme la ferme que l'écran montrait : celle que la page résout à cet instant (`getScreen()`) doit être la
	 * même, sans quoi les prix tapés pour l'une s'écriraient sur l'autre, ou sur une réponse sans compte. Elle s'est
	 * détachée du réseau, ou la collecte ne la demande plus : qui gère cette ferme le lit. Tout autre compte garde l'erreur,
	 * qu'il en ait changé dans un autre onglet ou qu'il forge l'envoi, que rien ne sépare.
	 */
	public static function checkStructurePosted(\structure\Structure $eStructureProducer, array $input): void {

		if(array_key_exists('structure', $input) === FALSE and $eStructureProducer->empty()) {
			return;
		}

		$structure = var_filter($input['structure'] ?? NULL, '?int');

		if($eStructureProducer->notEmpty() and $structure === $eStructureProducer['id']) {
			return;
		}

		if(\structure\StructureLib::getById($structure)->canManage()) {
			throw new \FailAction('quotation\Response::structureChanged');
		}

		throw new \NotExpectedAction('Structure is not the one of the screen');

	}

	/**
	 * Un membre sans ferme répond une fois : une seconde réponse le compterait deux fois dans le réseau. Le formulaire était
	 * à l'écran avant que la première parte.
	 */
	public static function checkAnsweredByEmail(Collect $eCollect): void {

		if($eCollect['answeredByEmail']) {
			Response::fail('answered');
		}

	}

	/**
	 * L'envoi de la grille d'une ferme. Rend le nombre de prix qu'elle a dans la collecte, ou NULL sans rien enregistrer
	 * quand il lui reste quelque chose à dire : ses prix attendent alors en session l'envoi de l'étape suivante
	 * (`answerMissing()`). Une grille vidée n'a rien à situer.
	 */
	public static function answerGrid(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, \structure\Structure $eStructureProducer, \Collection $cQuotation, array $input): ?int {

		if($eStructureProducer['missing'] !== []) {

			$fw = new \FailWatch();

			self::checkPricesStructure($eStructureCommunity->community(), $eCollect, $eStructureProducer, $cQuotation, $input);

			$fw->validate();

			self::setPending($eStructureCommunity, $cQuotation, $input, self::getPrices($cQuotation));

			if(self::countPending($eStructureCommunity) > 0) {
				return NULL;
			}

		}

		$prices = self::answerStructure($eStructureCommunity, $eUser, $eCollect, $eStructureProducer, $cQuotation, $input);

		self::clearPending($eStructureCommunity);

		return $prices;

	}

	/**
	 * L'envoi de ce qui manquait à la ferme, avec les prix de sa grille, qui attendent en session. Rend NULL sans rien
	 * écrire quand un autre envoi les a déjà pris.
	 */
	public static function answerMissing(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, \structure\Structure $eStructureProducer, \Collection $cQuotation, array $input): ?int {

		if(self::takePending($eStructureCommunity) === FALSE) {
			return NULL;
		}

		try {
			$prices = self::answerStructure($eStructureCommunity, $eUser, $eCollect, $eStructureProducer, $cQuotation, ['price' => self::getPending($eStructureCommunity)] + $input);
		} catch(\Throwable $e) {
			self::releasePending($eStructureCommunity);
			throw $e;
		}

		self::clearPending($eStructureCommunity);

		return $prices;

	}

	// Ce que l'écran dit d'un envoi : la première réponse à la collecte, celle qui fait aussi entrer la ferme dans le
	// réseau, ou la correction d'une réponse déjà donnée.
	const SENT_NEW = 'new';
	const SENT_SHARED = 'shared';
	const SENT_CORRECTED = 'corrected';

	/**
	 * Quand la ferme, ou la réponse sans compte, a répondu à la collecte. NULL quand elle n'y a pas répondu, ou qu'elle en
	 * a retiré tous ses prix (`$prices`).
	 */
	public static function getAnsweredAt(Collect $eCollect, \structure\Structure $eStructureProducer, Response $eResponse, array $prices): ?string {

		if($eStructureProducer->notEmpty()) {
			return $eStructureProducer['answeredAt'];
		}

		if($eCollect->empty() or $eResponse->empty() or $prices === []) {
			return NULL;
		}

		return CollectResponseLib::getAnswers($eCollect, new \Collection([$eResponse['id'] => $eResponse]))[$eResponse['id']];

	}

	/**
	 * Ce que sera l'envoi d'une ferme, lu avant lui (`CollectLib::getStructureResponse()`).
	 */
	public static function getSent(\structure\Structure $eStructureProducer): string {

		if($eStructureProducer['answered']) {
			return self::SENT_CORRECTED;
		}

		return ($eStructureProducer['sharing'] === CollectLib::SHARING_NONE) ? self::SENT_SHARED : self::SENT_NEW;

	}

	/**
	 * Enregistre la réponse d'une ferme à une collecte (`CollectLib::getStructureResponse()`) et rend le nombre de prix
	 * qu'elle y a : ses prix et leur confirmation, qui la dit répondue, avec ce que l'écran a annoncé, son entrée dans
	 * le réseau ou la reprise de sa contribution, et ce qui lui manquait (`getMissing()`). Tout s'écrit ou rien.
	 *
	 * `$cQuotation` est la grille de la collecte, qui porte les prix en cours de la ferme (`SuggestionLib::fillOpen()`),
	 * et l'envoi se réduit à ses cases : la page n'écrit que ce qu'elle a montré, et les autres prix de la ferme restent
	 * tels quels. Le nombre de prix exigé est celui du réseau, compté sur cette grille comme pour une réponse sans compte.
	 */
	public static function answerStructure(\structure\Structure $eStructureCommunity, \user\User $eUser, Collect $eCollect, \structure\Structure $eStructureProducer, \Collection $cQuotation, array $input): int {

		$fw = new \FailWatch();

		$prices = self::getGridPrices($cQuotation, $input);
		$isEmptied = (array_filter($prices, fn(string $price) => $price !== '') === []);
		$missingAsked = $isEmptied ? [] : self::getMissingByPrices($eStructureProducer, $cQuotation, $prices);

		self::checkPricesStructure($eStructureCommunity->community(), $eCollect, $eStructureProducer, $cQuotation, $input);

		$properties = self::buildMissing($eStructureProducer, $missingAsked, $input);

		$fw->validate();

		\structure\Structure::model()->beginTransaction();

		try {

			// Avant toute lecture : ce qui suit relit l'état que l'écran a montré, tel qu'un envoi concurrent l'a laissé
			SuggestionLib::lock($eStructureProducer);

			$eCollectCurrent = CollectLib::getByReference($eStructureCommunity, $eCollect['hash']);

			CollectLib::checkResponse($eCollectCurrent);

			$fw->validate();

			[$cStructureResponse] = CollectLib::getStructuresResponse($eStructureCommunity, $eUser, $eCollectCurrent);

			if($cStructureResponse->offsetExists($eStructureProducer['id']) === FALSE) {
				Response::fail('structureChanged');
				$fw->validate();
			}

			['sharing' => $sharing, 'missing' => $missing] = $cStructureResponse[$eStructureProducer['id']];

			// L'envoi ne rouvre que ce que l'écran a dit qu'il rouvrirait, et n'écrit que ce qui manque encore
			if(
				($sharing !== CollectLib::SHARING_ACTIVE and $sharing !== ($input['sharing'] ?? NULL)) or
				($isEmptied === FALSE and $missing !== $eStructureProducer['missing'])
			) {
				Response::fail('structureChanged');
				$fw->validate();
			}

			if($sharing === CollectLib::SHARING_NONE) {

				// Aucun partage ouvert : la ferme envoie ses prix, elle n'a rien accepté d'autre
				\structure\AffiliationLib::create(new \structure\Affiliation([
					'user' => $eUser,
					'structureProducer' => $eStructureProducer,
					'structureCommunity' => $eStructureCommunity,
				]), []);

				$fw->validate();

			} else if($sharing === CollectLib::SHARING_STOPPED) {
				\structure\AffiliationLib::setContribution($eStructureProducer, $eStructureCommunity, TRUE);
			}

			if($properties !== []) {
				\structure\StructureLib::update($eStructureProducer, $properties);
			}

			if($isEmptied === FALSE and $missing !== []) {

				if(in_array('organic', $missingAsked, TRUE)) {
					ContributeLib::createProductions($eStructureProducer, self::getSectorsOpening($cQuotation, $prices), $eStructureProducer['organic']);
				}

				[$cStructureResponse] = CollectLib::getStructuresResponse($eStructureCommunity, $eUser, $eCollectCurrent);

				if(
					$cStructureResponse->offsetExists($eStructureProducer['id']) === FALSE or
					$cStructureResponse[$eStructureProducer['id']]['scoped'] === FALSE
				) {
					Response::fail('structureOutside');
				}

				$fw->validate();

			}

			SuggestionLib::updateGrid($eStructureProducer, $cQuotation, ['price' => $prices], minimum: 0);

			SuggestionLib::fillOpen($eStructureProducer, $cQuotation);

			// La confirmation du jour vaut pour tous les prix de la ferme, ceux de sa page comme ceux que seul le réseau demande
			SubmissionLib::confirm($eStructureProducer, SuggestionLib::getByStructure($eStructureProducer)->appendCollection($cQuotation));

			$fw->validate();

		}
		catch(\Exception $e) {
			\structure\Structure::model()->rollBack();
			throw $e;
		}

		\structure\Structure::model()->commit();

		return count(self::getPrices($cQuotation));

	}

	/**
	 * Date la dernière saisie de la réponse, et la rend aux relevés du réseau si elle en
	 * avait été retirée.
	 *
	 * À l'enregistrement des prix et jamais à l'ouverture du lien : sinon regarder
	 * suffirait à faire réapparaître, vide, une ligne que le réseau a écartée. La date
	 * est celle que lisent « Dernière réponse » et « Vos prix du … ».
	 */
	public static function activate(Response $eResponse): void {

		$eResponse['status'] = Response::ACTIVE;
		$eResponse['updatedAt'] = new \Sql('NOW()');

		self::update($eResponse, ['status', 'updatedAt']);

	}

	/**
	 * Retire une réponse des relevés du réseau.
	 *
	 * ⚠️ **Désactivée et non supprimée**, comme `CommunityLib::deleteQuotation()` le
	 * fait d'une cotation, et pour une raison de plus : `quotationRespondent` n'est
	 * atteinte par aucune purge, si bien qu'une ligne supprimée y laisserait des
	 * références mortes à jamais. Les prix, eux, partent vraiment — c'est ce qui fait
	 * cesser la contribution au prochain arrêté, et le texte de confirmation le dit.
	 */
	public static function delete(Response $e): void {

		// Les prix et le statut ensemble, et la lecture des prix avec eux : interrompu entre
		// les deux, le retrait laisserait une réponse encore active à qui il manque une partie
		// de ses prix, et un prix enregistré entre la lecture et l'écriture lui survivrait.
		Response::model()->beginTransaction();

		// Le verrou des envois de la réponse (`updatePrices()`), pris avant toute lecture : un
		// prix qu'un envoi concurrent a validé est relu et supprimé avec les autres.
		Response::model()
			->select('id')
			->whereId($e)
			->getForUpdate();

		$cSuggestion = Suggestion::model()
			->select(['id'])
			->whereResponse($e)
			->getCollection();

		foreach($cSuggestion as $eSuggestion) {
			SuggestionLib::delete($eSuggestion);
		}

		$e['status'] = Response::INACTIVE;
		$e['updatedAt'] = new \Sql('NOW()');

		self::update($e, ['status', 'updatedAt']);

		Response::model()->commit();

	}

}
?>

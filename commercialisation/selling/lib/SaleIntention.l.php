<?php
namespace selling;

/**
 * « vente Sobio Mozac » : le client d'une nouvelle vente, choisi dans le champ de saisie, qui ouvre ensuite le
 * formulaire « Nouvelle vente » à son nom (`SaleIntentionUi::getResults()`). Le champ ne saisit pas les articles,
 * et la vente ne s'écrit jamais d'ici : `resolve()` ne rend jamais `EntryLib::WRITE`.
 *
 * L'objet est le client, parmi les clients actifs de la structure. Le verbe est obligatoire (`isExplicit()`,
 * décidé le 18/10, Q2) : un client et une espèce peuvent porter le même nom.
 */
class SaleIntentionLib extends \entry\IntentionLib {

	const LISTED = 20;

	public static function getWords(): array {
		return ['vente', 'vendu', 'vendus', 'vendre'];
	}

	public static function isExplicit(): bool {
		return TRUE;
	}

	// Un client se trouve depuis le champ vide, le choisir posant le verbe que la phrase ne devine pas.
	public static function isSearched(): bool {
		return TRUE;
	}

	// Le droit d'écrire une vente (`Sale::canWrite()`), que la lecture demande déjà : elle montre les clients.
	public static function canWrite(\structure\Structure $eStructure): bool {
		return $eStructure->canWriteSelling();
	}

	// L'import d'une vente faite ailleurs : le dépôt là où l'offre l'ouvre, et sans elle son aperçu, comme le bouton de
	// l'en-tête des ventes (décidé le 2026-11-15). Rien là où l'import n'est pas ouvert.
	// Le droit de `Document::canCreate()`, écrire les ventes, est celui de l'intention (`canWrite()`), qui seule
	// est lue ici (`entry:read`). Son état se lit sur la structure de la phrase, que le champ poste, et non sur
	// `Document`, qui la prend à la connexion : la lecture ne connecte pas la structure qu'elle charge. Un document lu
	// devient une vente : l'import se ferme là où la structure ne peut pas en créer (`Sale::acceptCreate()`).
	public static function getAttach(\structure\Structure $eStructure): ?string {

		if(new Sale(['structure' => $eStructure])->acceptCreate() === FALSE) {
			return NULL;
		} else if(\external\ExternalSetting::acceptStructure($eStructure)) {
			return self::ATTACH_DEPOSIT;
		} else if(\external\ExternalSetting::isEnabled($eStructure)) {
			return self::ATTACH_PREVIEW;
		} else {
			return NULL;
		}

	}

	/**
	 * Les clients actifs de la structure, par nom. La phrase peut nommer n'importe lequel : la lecture les prend
	 * tous, et seule la liste se borne (`getShown()`).
	 *
	 * Les clients inactifs suivent à part (`cCustomerInactive`), pour le seul refus qui les nomme (`getMissing()`),
	 * jamais proposés.
	 *
	 * `homonym` dit qu'un autre client actif porte le même nom aux accents et aux majuscules près (`readObject()`).
	 */
	public static function getObjects(\structure\Structure $eStructure, array $reading, \Collection $cElementRead = new \Collection()): \Collection {

		// Les clients ne dépendent ni du jour dit ni d'aucun complément : une seconde lecture de la même phrase
		// demande les mêmes.
		if($cElementRead->notEmpty()) {
			return $cElementRead;
		}

		$cCustomer = Customer::model()
			->select(['id', 'name', 'type', 'status'])
			->whereStructure($eStructure)
			->whereName('!=', NULL)
			->sort(['name' => SORT_ASC])
			->getCollection(NULL, NULL, 'id');

		$cCustomerActive = $cCustomer->find(fn(Customer $eCustomer) => $eCustomer['status'] === Customer::ACTIVE);
		$cCustomerActive->setProperty('cCustomerInactive', $cCustomer->find(fn(Customer $eCustomer) => $eCustomer['status'] === Customer::INACTIVE));

		$names = [];

		foreach($cCustomerActive as $eCustomer) {
			$name = implode(' ', \entry\EntryLib::split($eCustomer['name']));
			$names[$name] = ($names[$name] ?? 0) + 1;
		}

		foreach($cCustomerActive as $eCustomer) {
			$eCustomer['homonym'] = ($names[implode(' ', \entry\EntryLib::split($eCustomer['name']))] > 1);
		}

		return $cCustomerActive;

	}

	/**
	 * La liste des clients, tant que la phrase n'en nomme aucun : au plus `LISTED`, les plus servis des douze
	 * derniers mois d'abord, puis par nom. Sans frappe, ce sont ceux qui ont acheté le plus récemment ; avec
	 * une frappe, ceux qu'elle trouve dans tout le fichier. Une seule requête, groupée par client, que la
	 * frappe borne aux clients trouvés.
	 */
	public static function getShown(\structure\Structure $eStructure, array $reading, \Collection $cElement): \Collection {

		if($reading['object']->notEmpty() or $cElement->empty()) {
			$cElement->setProperty('partial', FALSE);
			return $cElement;
		}

		$cSale = Sale::model()
			->select([
				'customer',
				'sales' => new \Sql('COUNT(*)', 'int'),
				'lastDeliveredAt' => new \Sql('MAX(deliveredAt)')
			])
			->whereStructure($eStructure)
			->whereDeliveredAt('>=', date('Y-m-d', \Clock::shift('- 12 MONTHS')))
			->whereCustomer('IN', $cElement->getIds(), if: $reading['pending'] !== NULL)
			->whereCustomer('!=', NULL)
			->group('customer')
			->getCollection();

		$sales = [];
		$deliveredAt = [];

		foreach($cSale as $eSale) {
			$sales[$eSale['customer']['id']] = $eSale['sales'];
			$deliveredAt[$eSale['customer']['id']] = $eSale['lastDeliveredAt'];
		}

		// Un client sans vente sur douze mois n'a pas de ligne dans le groupement.
		foreach($cElement as $eCustomer) {
			$eCustomer['sales'] = $sales[$eCustomer['id']] ?? 0;
			$eCustomer['lastDeliveredAt'] = $deliveredAt[$eCustomer['id']] ?? '';
		}

		// Sans frappe, les clients les plus récents, rangés ensuite comme ceux qu'une frappe trouve.
		if($reading['pending'] === NULL) {

			$cElement->sort(['lastDeliveredAt' => SORT_DESC, 'name' => SORT_ASC], natural: TRUE);

			$cCustomer = self::sliceShown($cElement, self::LISTED);
			$cCustomer->sort(['sales' => SORT_DESC, 'name' => SORT_ASC], natural: TRUE);

			return $cCustomer;

		}

		$cElement->sort(['sales' => SORT_DESC, 'name' => SORT_ASC], natural: TRUE);

		return self::sliceShown($cElement, self::LISTED);

	}

	/**
	 * La phrase qui nomme un client inactif, et lui seul, le dit plutôt que de proposer d'en créer un second :
	 * « vente lefort » quand Marie Lefort est inactive, par son nom commencé ou entier.
	 * Sinon, le refus cite le mot qui tient la place du client.
	 */
	public static function getMissing(\structure\Structure $eStructure, array $reading, \Collection $cCustomer, bool $ending, bool $implicit): ?array {

		// Un actif que la frappe trouve passe devant : la liste le propose.
		if(\entry\EntryLib::findObjects($cCustomer, $reading['pending'])->notEmpty()) {
			return NULL;
		}

		$cCustomerInactive = $cCustomer->getProperty('cCustomerInactive');

		$cCustomerNamed = \entry\EntryLib::findObjects($cCustomerInactive, $reading['pending']);

		if($cCustomerNamed->count() === 1) {
			return ['reason' => 'inactive', 'object' => $cCustomerNamed->first()];
		}

		$words = \entry\EntryLib::split($reading['pending']);
		$key = self::readName($cCustomerInactive, $words);

		if($key !== NULL) {
			return ['reason' => 'inactive', 'object' => $cCustomerInactive[$key]];
		}

		return ['reason' => 'object', 'value' => \entry\EntryLib::split($reading['pending'])[0]];

	}

	/**
	 * Le client actif dont le nom est la plus longue suite de mots de la phrase (`IntentionLib::readName()`). Un nom
	 * que porte aussi un autre client actif ne dit pas lequel : il ne se lit pas, et la liste propose les deux.
	 */
	public static function readObject(\Collection $cCustomer, array &$words): Customer {

		$wordsRead = $words;
		$key = self::readName($cCustomer, $wordsRead);

		if($key === NULL or $cCustomer[$key]['homonym']) {
			return new Customer();
		}

		$words = $wordsRead;

		return $cCustomer[$key];

	}

	// Le client nommé se choisit dans la liste, qui mène à son formulaire : il n'y a rien d'autre à lire.
	public static function resolve(\structure\Structure $eStructure, array &$reading, array $answers): void {
	}

	// La vente s'écrit par son formulaire, jamais par le champ (`resolve()`) : rien ne se prépare, ne s'écrit ni ne
	// s'annule ici, et une demande d'annulation, qui ne peut porter qu'un ticket périmé, ne trouve rien.
	public static function prepare(\structure\Structure $eStructure, array &$reading): void {
		throw new \UnsupportedException();
	}

	public static function write(\structure\Structure $eStructure, array &$reading): void {
		throw new \UnsupportedException();
	}

	public static function getModel(): \ModuleModel {
		return Sale::model();
	}

	public static function getCancelFail(): string {
		return 'selling\Sale::entryCancellable';
	}

	public static function getCancellation(\structure\Structure $eStructure, string $ticket): ?array {
		return NULL;
	}

	public static function cancel(array $cancellation): bool {
		return FALSE;
	}

}
?>

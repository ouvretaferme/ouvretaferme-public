<?php
namespace journal;

Class JournalCodeLib extends JournalCodeCrud {

	use \ModuleDeferred;

	public static function getPropertiesCreate(?string $origin = NULL): array {

		$properties = ['name', 'code', 'color', 'isReversable', 'isDisplayed', 'documentNumberAuto'];

		// Sous une clé d'API, chaque propriété de la liste est exigée du corps (Api::convertProperties()) :
		// y ajouter isBilan refuserait la création de tout client qui ne l'envoie pas
		if($origin !== 'api') {
			$properties[] = 'isBilan';
		}

		return $properties;

	}
	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['name', 'color', 'isReversable', 'isDisplayed', 'documentNumberAuto'];
	}

	/**
	 * Les journaux de la structure connectée, lus une fois par processus.
	 *
	 * Le cache est porté ici et non par getCache() du module, qui n'offre aucun effacement : une
	 * écriture le laisserait périmé jusqu'à la fin du processus, et Operation::getSelection() y
	 * résout le journal de chaque écriture. Un journal créé puis relu en ressortait vide, ce qui
	 * suffit à faire disparaître les écritures d'un regroupement indexé sur lui.
	 *
	 * Indexé par structure et jamais dans un scalaire : un script CLI en traverse plusieurs.
	 */
	private static array $cJournalCodeByStructure = [];

	public static function deferred(): \Collection {

		$structureId = \structure\Structure::getConnected()['id'];

		return self::$cJournalCodeByStructure[$structureId] ??= JournalCode::model()
			->select(JournalCode::getSelection())
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

	}

	public static function clearCache(): void {

		unset(self::$cJournalCodeByStructure[\structure\Structure::getConnected()['id']]);

	}

	public static function create(JournalCode $e): void {

		parent::create($e);

		self::clearCache();

	}

	public static function update(JournalCode $e, array $properties): void {

		parent::update($e, $properties);

		self::clearCache();

	}
	
	public static function askByCode(string $code): JournalCode {

		$cJournalCode = self::deferred();
		
		$cJournalCodeFiltered = $cJournalCode->find(fn($e) => $e['code'] === $code);
		if($cJournalCodeFiltered->notEmpty()) {
			return $cJournalCodeFiltered->first();
		}
		
		return new JournalCode();

	}

	/**
	 * Le journal de banque à écrire sur une pièce de règlement. Absent de la structure, il est rendu
	 * sans id : un export en lecture seule doit nommer son journal sans rien créer.
	 */
	public static function getBank(): JournalCode {

		$eJournalCode = self::askByCode(JournalSetting::JOURNAL_CODE_BANK);

		if($eJournalCode->notEmpty()) {
			return $eJournalCode;
		}

		return new JournalCode([
			'code' => JournalSetting::JOURNAL_CODE_BANK,
			'name' => JournalCodeUi::getBankName(),
		]);

	}

	/**
	 * Le journal de banque, créé s'il manque. Les journaux de `companyJournalCode` ne le portent pas,
	 * il naît donc à la première pièce qui en a besoin. Masqué des onglets, que l'onglet calculé sur
	 * le 512 couvre déjà, et non personnalisé pour ne pas pouvoir être supprimé.
	 */
	public static function askBank(): JournalCode {

		$eJournalCode = self::getBank();

		if($eJournalCode->exists() === FALSE) {

			$eJournalCode['isCustom'] = FALSE;
			$eJournalCode['isDisplayed'] = FALSE;

			self::create($eJournalCode);

		}

		return $eJournalCode;

	}

	/**
	 * Le journal des écritures extournables que la clôture passe elle-même (factures non parvenues,
	 * factures à établir), créé au premier enregistrement. Extournable, puisque c'est tout son objet ;
	 * affiché, l'utilisateur devant retrouver ces écritures ; non personnalisé pour ne pas pouvoir
	 * être supprimé ; sans numéro de pièce automatique, chaque ligne portant la pièce qui la fonde.
	 *
	 * Un journal du même code déjà créé par la structure est repris tel quel : c'est le sien.
	 */
	public static function askReversable(): JournalCode {

		$eJournalCode = self::askByCode(JournalSetting::JOURNAL_CODE_REVERSABLE);

		if($eJournalCode->notEmpty()) {
			return $eJournalCode;
		}

		$eJournalCode = new JournalCode([
			'code' => JournalSetting::JOURNAL_CODE_REVERSABLE,
			'name' => JournalCodeUi::getReversableName(),
			'isCustom' => FALSE,
			'isBilan' => FALSE,
			'isReversable' => TRUE,
			'isDisplayed' => TRUE,
			'documentNumberAuto' => FALSE,
		]);

		self::create($eJournalCode);

		return $eJournalCode;

	}

	public static function getForBilan(): \Collection {

		$cJournalCode = self::deferred();

		return $cJournalCode->find(fn($e) => $e['isBilan'] === TRUE);

	}

	public static function getByCode(string $code): JournalCode {

		$cJournalCode = self::deferred();

		return $cJournalCode->find(fn($e) => $e['code'] === $code, limit: 1, default: new JournalCode());

	}

	/**
	 * Les comptes dont on choisit le journal, au dernier exercice ouvert. Jamais ceux du plan générique, dont les
	 * identifiants et les journaux sont ceux de la base commune. Un compte masqué ou à deux chiffres garde le sien, que
	 * la page des comptes ne change pas non plus.
	 */
	public static function getAccounts(): \Collection {

		$eFinancialYear = \financialYear\FinancialYearLib::getLastOpen();

		if($eFinancialYear->empty()) {
			return new \Collection();
		}

		return \account\AccountLib::deferred(\structure\Structure::getConnected(), $eFinancialYear)
			->find(fn($e) => $e->acceptUpdateJournalCode());

	}

	public static function countAccountsByJournalCode(\Collection $cJournalCode): void {

		$cAccount = self::getAccounts();

		foreach($cJournalCode as $eJournalCode) {
			$eJournalCode['accounts'] = $cAccount->find(fn($e) => $e['journalCode']->is($eJournalCode))->count();
		}

	}

	/**
	 * Rattache au journal les comptes de $accounts, et en détache ceux qu'il avait et qui n'y sont plus.
	 *
	 * @return int[] Le nombre de comptes rattachés, puis de comptes détachés
	 */
	public static function updateAccountsForJournalCode(JournalCode $eJournalCode, array $accounts): array {

		$cAccount = self::getAccounts();

		$cAccountAdded = $cAccount->find(fn($e) => in_array($e['id'], $accounts) and $e['journalCode']->is($eJournalCode) === FALSE);
		$cAccountRemoved = $cAccount->find(fn($e) => in_array($e['id'], $accounts) === FALSE and $e['journalCode']->is($eJournalCode));

		\account\Account::model()->beginTransaction();

		\account\AccountLib::updateJournalCode($cAccountAdded, $eJournalCode);
		\account\AccountLib::updateJournalCode($cAccountRemoved, new JournalCode());

		\account\Account::model()->commit();

		return [$cAccountAdded->count(), $cAccountRemoved->count()];

	}

	public static function delete(JournalCode $e): void {

		JournalCode::model()->beginTransaction();

		parent::delete($e);

		\account\Account::model()
			->whereJournalCode($e)
			->update(['journalCode' => NULL]);

		JournalCode::model()->commit();

		self::clearCache();

	}

}

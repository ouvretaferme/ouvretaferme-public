<?php
namespace asset;

/**
 * L'auteur des fiches d'immobilisation posées par les tests du paquet.
 *
 * `asset.createdBy` n'est pas nullable et le cadriciel le remplit avec l'utilisateur connecté
 * (`SPECIAL(user)`), qu'aucune session ne pose en ligne de commande. Huit fichiers réglaient la
 * question de la même façon : un tri par identifiant décroissant sur les fiches, c'est-à-dire
 * l'auteur de la dernière du parc, avec un repli sur le premier compte de la base. Deux défauts à cela, et
 * c'est la doctrine du 16/09 (« que ça ne dépende pas du contenu ») : un essai manuel dans le
 * produit déplace cette dernière fiche, et une base sans immobilisation faisait porter les écritures
 * à un identifiant écrit en dur qui ne désigne personne en particulier.
 *
 * L'équipe de la structure, elle, est du décor au même titre que son exercice ouvert ou son plan de
 * comptes : elle se lit, elle ne se pose pas. Un cas qui s'en sert le déclare par `requireUser()`,
 * qui rend FALSE et nomme ce qui manque plutôt que de laisser l'écriture échouer sur une clé
 * étrangère.
 *
 * La fiche elle-même se pose par `asset()`, saisie par `build()` et portée par ce même auteur.
 *
 * ⚠️ `eAssetCreated()` est déclaré `private` avec quatre signatures
 * différentes dans quatre de ces fichiers, et une méthode de ce nom ici ferait disparaître les
 * quatre du run sur une erreur de compilation, sans un seul échec au compteur.
 *
 * `AssetApiTest` étend `\dev\ApiTest` et ne peut pas hériter d'ici : il appelle la forme statique.
 */
abstract class AssetFixtureTest extends \account\AccountingTest {

	private \user\User $eUser;

	public function setUp(): void {

		parent::setUp();

		// \Test garde l'objet d'une méthode à l'autre : le décor se relit à chaque méthode.
		$this->eUser = new \user\User();

	}

	/**
	 * Un membre de l'équipe de la structure : ce que `createdBy` porte dans le produit, où l'auteur
	 * est l'utilisateur connecté.
	 */
	protected function getUser(): \user\User {

		if($this->eUser->empty()) {
			$this->eUser = self::getUserByStructure($this->eStructure);
		}

		return $this->eUser;

	}

	protected function requireUser(): bool {

		return $this->assertTrue($this->getUser()->notEmpty(), 'la structure '.static::STRUCTURE.' a un membre, auteur des fiches posées');

	}

	/**
	 * Une fiche d'immobilisation corporelle en cours, amortie en linéaire sur cinq ans à partir du
	 * premier jour de l'exercice, saisie comme le formulaire la poste : `build()` puis le Lib. Une
	 * saisie que le produit refuserait lève en nommant le contrôle, au lieu de poser une fiche
	 * impossible que le test lirait ensuite pour vraie. `$input` surcharge la saisie
	 * (`economicDuration`, `acquisitionDate`, `value`…), `$eAssetInProgress` l'immobilisation en cours que
	 * la fiche met en service. `$enteredBeforeResumeRule` pose une fiche en service dans un exercice clos sans
	 * reprise, que la création refuse désormais (`Asset::startDate.closed`) mais que la base garde quand elle a été
	 * saisie avant cette règle.
	 */
	public static function asset(\financialYear\FinancialYear $eFinancialYear, array $input = [], Asset $eAssetInProgress = new Asset(), bool $enteredBeforeResumeRule = FALSE): Asset {

		$eFinancialYearStart = $enteredBeforeResumeRule ? \financialYear\FinancialYearLib::getByDate($input['startDate'] ?? $eFinancialYear['startDate']) : new \financialYear\FinancialYear();

		$eAsset = new Asset();

		self::beforeClosing($eFinancialYearStart, function() use($eFinancialYear, $input, $eAssetInProgress, &$eAsset) {

			$eAsset = self::buildAssetForm($eFinancialYear, $input);
			$eAsset['eAssetInProgress'] = $eAssetInProgress;

			AssetLib::create($eAsset);

		});

		return AssetLib::getById($eAsset['id']);

	}

	/**
	 * Ce que `$write` enregistre dans un exercice clos du décor l'a été avant sa clôture : les Lib refusent d'y écrire une
	 * fiche ou une dépréciation. L'exercice n'est rouvert que le temps de `$write`, même si `$write` lève. Ouvert ou vide,
	 * il ne change pas.
	 *
	 * Un exercice resté ouvert, en base ou dans une mémoire, ferait passer un cas sur un exercice qui n'est plus clos : la
	 * méthode lève s'il n'est pas rendu à l'identique.
	 */
	public static function beforeClosing(\financialYear\FinancialYear $eFinancialYear, \Closure $write): void {

		if($eFinancialYear->empty() or $eFinancialYear['status'] !== \financialYear\FinancialYear::CLOSE) {
			$write();
			return;
		}

		$eStructure = \structure\Structure::getConnected();
		$read = fn(): array => \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::model()->getProperties())
			->whereId($eFinancialYear['id'])
			->get()
			->getArrayCopy();

		$rowBefore = $read();

		self::setFinancialYearStatus($eStructure, $eFinancialYear, \financialYear\FinancialYear::OPEN);

		try {
			$write();
		} finally {
			self::setFinancialYearStatus($eStructure, $eFinancialYear, \financialYear\FinancialYear::CLOSE);
		}

		if(
			$read() != $rowBefore or
			$eFinancialYear['status'] !== \financialYear\FinancialYear::CLOSE or
			\financialYear\FinancialYearLib::getAll()->find(fn($e) => $e->is($eFinancialYear), limit: 1)['status'] !== \financialYear\FinancialYear::CLOSE or
			\financialYear\FinancialYearLib::getOpenFinancialYears()->contains(fn($e) => $e->is($eFinancialYear))
		) {
			throw new \Exception('décor : l\'exercice '.$eFinancialYear['id'].' n\'est pas rendu clos à l\'identique');
		}

	}

	/** Une dépréciation ou une reprise du décor, enregistrée avant la clôture de son exercice s'il est clos. */
	protected static function depreciateBeforeClosing(Depreciation $eDepreciation): void {
		self::beforeClosing($eDepreciation['financialYear'], fn() => DepreciationLib::create($eDepreciation));
	}

	/** La fiche d'`asset()` telle que le formulaire la poste, avant son enregistrement. */
	protected static function buildAssetForm(\financialYear\FinancialYear $eFinancialYear, array $input = []): Asset {

		// Les exercices du décor ont des dates fixes : l'exercice ouvert « courant » disparaît quand
		// l'année réelle les dépasse, et la saisie échouerait alors sur un contrôle sans rapport.
		$eStructure = \structure\Structure::getConnected();

		if($eFinancialYear->empty()) {
			throw new \Exception('fiche du décor sans exercice : exercice vide sur la structure '.$eStructure['id']);
		}

		$eUser = self::getUserByStructure($eStructure);

		if($eUser->empty()) {
			throw new \Exception('fiche du décor sans auteur : la structure '.$eStructure['id'].' n\'a aucun membre');
		}

		// Les contrôles de la fiche lisent l'exercice du contexte, que StructureLib::load() pose sur le web.
		$eStructure['eFinancialYear'] = $eFinancialYear;

		$eAsset = new Asset();

		$fw = new \FailWatch();

		$eAsset->build(AssetLib::getPropertiesCreate(), $input + [
			'accountNumber' => '215',
			'accountLabel' => '21540000',
			'acquisitionDate' => $eFinancialYear['startDate'],
			'acquisitionVat' => TRUE,
			'value' => 1200.0,
			'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR,
			'fiscalMode' => Asset::LINEAR,
			'startDate' => $eFinancialYear['startDate'],
			'description' => 'Décor',
			'economicDuration' => 60,
			'economicDurationScale' => 'month',
			'fiscalDuration' => 60,
			'fiscalDurationScale' => 'month',
			'isExcess' => FALSE,
			'economicAmortization' => 0.0,
		]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('fiche du décor refusée : '.json_encode($fw->get())));

		$eAsset['createdBy'] = $eUser;

		return $eAsset;

	}

	/**
	 * Sans build() : l'écran de l'exercice ne rouvre pas un exercice clos. FinancialYearLib mémoïse les exercices, d'où la
	 * purge.
	 */
	private static function setFinancialYearStatus(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, string $status): void {

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => $status]);
		\financialYear\FinancialYearLib::deleteCache($eStructure);

	}

	/** La même lecture, pour les tests du paquet qui étendent une autre base que celle-ci. */
	public static function getUserByStructure(\structure\Structure $eStructure): \user\User {

		$cUser = \structure\MemberLib::getUsersByStructure($eStructure);

		return $cUser->notEmpty() ? $cUser->first() : new \user\User();

	}

	/** Les lignes d'une écriture, aperçue ou écrite, par compte, sens et montant, dans un ordre qui ne dépend pas de leur création. */
	protected function describeEntries(\Collection $cOperation): array {

		$entries = [];

		foreach($cOperation as $eOperation) {
			$entries[] = $eOperation['accountLabel'].' '.$eOperation['type'].' '.number_format((float)$eOperation['amount'], 2, '.', '');
		}

		sort($entries);

		return $entries;

	}

	/**
	 * La reprise que la clôture écrivait avant la borne sur un 145 sans dotation, au débit du 145 et au crédit du compte
	 * de reprise, datée de la clôture et liée à la fiche. Le code ne l'écrit plus : le décor la pose comme une écriture
	 * passée.
	 */
	protected function writeRecoveryBeforeBound(\financialYear\FinancialYear $eFinancialYear, Asset $eAsset, float $amount): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ASSETS);
		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN);

		foreach([
			\account\AccountSetting::EXCESS_AMORTIZATION_CLASS => \journal\OperationElement::DEBIT,
			\account\AccountSetting::RECOVERY_EXCEPTIONAL_ON_ASSET_DEPRECIATION => \journal\OperationElement::CREDIT,
		] as $class => $type) {

			$eAccount = \account\AccountLib::askByClass((string)$class);

			\journal\OperationLib::createFromValues([
				'accountNumber' => $eAccount['class'],
				'accountLabel' => \account\AccountLabelLib::pad($eAccount['class']),
				'document' => 'Décor',
				'date' => $eFinancialYear['endDate'],
				'paymentDate' => NULL,
				'description' => 'Décor',
				'amount' => $amount,
				'type' => $type,
				'financialYear' => $eFinancialYear['id'],
				'hash' => $hash,
				'journalCode' => $eJournalCode['id'],
			], eAsset: AssetLib::getById($eAsset['id']), assetMode: \journal\OperationAsset::AMORTIZATION);

		}

	}

}
?>

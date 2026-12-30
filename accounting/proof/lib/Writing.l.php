<?php
namespace proof;

/**
 * Les écritures qu'un justificatif lu propose (lot 3, L3-1 à L3-4) : une par taux lu quand ce qui a
 * été lu retombe sur l'opération, sinon une seule, qui ne reprend aucun montant lu (R-15).
 */
class WritingLib {

	// Ce qui a été lu retombe sur l'opération : tiers, pièce, compte, taux et montants
	const FULL = 'full';

	// Le TTC lu ne vaut pas celui de l'opération
	const AMOUNT_MISMATCH = 'amount-mismatch';

	// HT et TVA lus ne font pas le TTC lu (CL-18)
	const VAT_MISMATCH = 'vat-mismatch';

	// Le justificatif porte déjà une écriture : la charge y est passée, l'opération ne la reprend pas (L3-17)
	const WRITTEN = 'written';

	// À l'engagement, la charge naît de la facture et l'opération bancaire la règle : rien n'est repris (applyChargeRefusal())
	const INVOICE_FIRST = 'invoice-first';

	// La dette de la structure envers son salarié, que la paie comme un virement à part éteignent (L3-3)
	const EMPLOYEE_CLASS = '421';

	// « Un associé » qui n'a pas encore de compte courant (G3-16) : le compte se crée avec l'écriture.
	const ASSOCIATE = 'associate';

	// « Payé par » l'opération bancaire rattachée : la même saisie écrit la facture et son règlement
	const CASHFLOW = 'cashflow';

	// Pourquoi l'opération rattachée ne se propose pas en payeur (getCashflowPayment())
	const ABSENCE_SEVERAL = 'several';
	const ABSENCE_ALLOCATED = 'allocated';
	const ABSENCE_DIRECTION = 'direction';
	const ABSENCE_AMOUNT = 'amount';
	const ABSENCE_LINES = 'lines';
	const ABSENCE_FINANCIAL_YEAR = 'financial-year';
	const ABSENCE_METHOD = 'method';
	const ABSENCE_OPEN_INVOICE = 'open-invoice';

	// Les valeurs lues que reprend la ligne qu'écrit un rapprochement au livre (`getAtOnce()`). Une valeur incertaine
	// n'est pas enregistrée (proof.yml, `doubted`) : le montant, la TVA et le tiers font la ligne, d'où viennent aussi
	// son compte et sa trame ; la date, le net à payer et l'échéance font la proposition elle-même, qui les compare à
	// l'opération. Le SIREN et le numéro de TVA ne servent qu'à reconnaître le tiers, que la première couvre
	const DOUBTED_AT_ONCE = [Proof::AMOUNT, Proof::VAT, Proof::THIRD_PARTY, Proof::DATE, Proof::AMOUNT_DUE, Proof::INSTALLMENTS];

	// La devise de la comptabilité, celle des écritures
	const CURRENCY = 'EUR';

	// L'écart de TVA entre une trame qui répartit et le justificatif au-delà duquel la trame est refusée ;
	// en deçà, elle s'applique et l'enregistrement attend que l'écart soit corrigé (décidé le 2026-11-12)
	const PATTERN_VAT_GAP = 0.05;

	/**
	 * Ce que l'attribution d'une opération bancaire reprend de ses justificatifs, quand elle s'attribue
	 * seule (planche 9) : un justificatif qui a ses valeurs, ou plusieurs dont les TTC font son montant
	 * (G3-6). `$used` est faux quand la personne a choisi « Ne pas utiliser » : le groupe reste, la
	 * grille repart de zéro.
	 */
	public static function prepareCashflow(\bank\Cashflow $eCashflow, \Collection $cCashflowGroup, float $amount, bool $used, \financialYear\FinancialYear $eFinancialYear): ?array {

		if($cCashflowGroup->count() !== 1) {
			return NULL;
		}

		return self::prepare(self::getProofsByCashflows([$eCashflow['id']])[$eCashflow['id']] ?? new \Collection(), $amount, self::getOperationType($eCashflow), $used, FALSE, $eFinancialYear);

	}

	/**
	 * Les justificatifs rattachés à ces opérations bancaires, tels que l'attribution les reprend.
	 *
	 * @return array<int, \Collection> les justificatifs, par id d'opération
	 */
	public static function getProofsByCashflows(array $cashflows): array {

		if($cashflows === []) {
			return [];
		}

		$cProofCashflow = Cashflow::model()
			->select(['proof', 'cashflow'])
			->whereCashflow('IN', $cashflows)
			->getCollection();

		$cProof = Proof::model()
			->select(self::getProofSelection())
			->whereId('IN', $cProofCashflow->getColumnCollection('proof')->getIds())
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		self::applyReversed($cProof);

		$proofs = [];

		foreach($cProof as $eProof) {

			foreach($cProofCashflow->find(fn(Cashflow $eProofCashflow) => $eProofCashflow['proof']->is($eProof)) as $eProofCashflow) {
				$proofs[$eProofCashflow['cashflow']['id']] ??= new \Collection();
				$proofs[$eProofCashflow['cashflow']['id']][$eProof['id']] = $eProof;
			}

		}

		return $proofs;

	}

	/** Le sens des écritures d'une opération bancaire. */
	private static function getOperationType(\bank\Cashflow $eCashflow): string {

		return match($eCashflow['type']) {
			\bank\Cashflow::DEBIT => \journal\Operation::DEBIT,
			\bank\Cashflow::CREDIT => \journal\Operation::CREDIT,
		};

	}

	public static function prepareCash(\cash\Cash $eCash, bool $used): ?array {

		$eCash->expects(['amountIncludingVat', 'type', 'date']);

		$cProof = Proof::model()
			->select(self::getProofSelection())
			->whereId('IN', new CashModel()->select('proof')->whereCash($eCash)->getSql())
			->getCollection();

		self::applyReversed($cProof);

		// Un échéancier porte une écriture par échéance déjà écrite, et rien ne dit laquelle : la ligne de caisse
		// se prépare donc comme une échéance qui attend encore. Une ligne qui doublerait une échéance écrite se
		// voit proposer compte et 0 %, sans TVA, et c'est la personne qui l'enregistre ou non
		foreach($cProof as $eProof) {

			if($eProof->isPaymentSchedule()) {
				$eProof['written'] = FALSE;
			}

		}

		$type = match($eCash['type']) {
			\cash\Cash::DEBIT => \journal\Operation::DEBIT,
			\cash\Cash::CREDIT => \journal\Operation::CREDIT,
		};

		return self::prepare($cProof, $eCash['amountIncludingVat'], $type, $used, TRUE, \financialYear\FinancialYearLib::getByDate($eCash['date']));

	}

	/**
	 * Les justificatifs des opérations attribuées ensemble, ou d'une ligne de caisse : le groupe
	 * « Justificatif » les montre même quand aucun ne remplit la grille (planche 14, G1-6).
	 */
	public static function getByCashflows(\Collection $cCashflow): \Collection {

		return Proof::model()
			->select(self::getFieldSelection())
			->whereId('IN', new CashflowModel()->select('proof')->whereCashflow('IN', $cCashflow)->getSql())
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	public static function getByCash(\cash\Cash $eCash): \Collection {

		return Proof::model()
			->select(self::getFieldSelection())
			->whereId('IN', new CashModel()->select('proof')->whereCash($eCash)->getSql())
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private static function getFieldSelection(): array {
		return ['id', ...Proof::getNameSelection(), 'type', 'files'];
	}

	/**
	 * Au rattachement, le numéro du justificatif comble la référence de pièce des écritures qui n'en
	 * portent pas : celles du groupe rattaché, ou issues de l'opération bancaire ou de la ligne de
	 * caisse rattachée (R-19b). Il ne remplace jamais une référence (R-19), et ne touche aucune écriture
	 * que `acceptWrite()` refuse (validée, d'un exercice clos, écrite par la clôture, d'à nouveau), ni
	 * une écriture reprise d'un FEC, que `acceptWrite()` laisse modifier en exercice ouvert : sa pièce est
	 * celle du fichier du cabinet, que le justificatif accompagne sans la réécrire.
	 */
	public static function updateMissingDocument(Proof $eProof, array $hashes): void {

		if($hashes === []) {
			return;
		}

		$document = Proof::model()
			->select('number')
			->whereId($eProof)
			->get()
			->getNumberDocument();

		if($document === NULL) {
			return;
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'number', 'vatDeclaration', 'isOpening', 'financialYear' => ['status']])
			->whereHash('IN', $hashes)
			->whereDocument(NULL)
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => ($eOperation->acceptWrite() and $eOperation->isFecImported() === FALSE));

		\journal\OperationLib::updateMissingDocument($cOperation, $document);

	}


	/**
	 * Au détachement, le numéro que le justificatif avait recopié (`updateMissingDocument()`) quitte les
	 * écritures : laissé, il justifierait le groupe à la place du justificatif retiré (décidé le
	 * 2026-11-13). Une pièce qui porte un autre numéro reste, qu'elle ait été saisie ou corrigée.
	 * Les justificatifs qui restent rattachés (`$cProof`) comblent ensuite la pièce vidée, comme à leur
	 * propre rattachement : celui qui porte le même numéro le remet.
	 */
	public static function deleteCopiedDocument(Proof $eProof, array $hashes, \Collection $cProof): void {

		$cOperation = self::getCopiedDocuments($eProof, $hashes);

		if($cOperation->empty()) {
			return;
		}

		\journal\OperationLib::deleteCopiedDocument($cOperation, $cOperation->first()['document']);

		foreach($cProof as $eProofRemaining) {
			self::updateMissingDocument($eProofRemaining, $hashes);
		}

	}

	/**
	 * Les écritures dont `deleteCopiedDocument()` effacera la pièce : celles qui portent le numéro du
	 * justificatif, sous la même règle que le rattachement qui l'a écrit. Une pièce reprise d'un FEC qui
	 * égale le numéro reste donc au détachement, et justifie encore son groupe (`OperationLib::remainsJustified()`).
	 */
	public static function getCopiedDocuments(Proof $eProof, array $hashes): \Collection {

		if($hashes === []) {
			return new \Collection();
		}

		$document = Proof::model()
			->select('number')
			->whereId($eProof)
			->get()
			->getNumberDocument();

		if($document === NULL) {
			return new \Collection();
		}

		return \journal\Operation::model()
			->select(['id', 'hash', 'number', 'document', 'vatDeclaration', 'isOpening', 'financialYear' => ['status']])
			->whereHash('IN', $hashes)
			->whereDocument($document)
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => ($eOperation->acceptWrite() and $eOperation->isFecImported() === FALSE));

	}

	/**
	 * Au rattachement, le tiers des écritures comble celui du justificatif qui n'en porte pas (R-61), quand
	 * elles n'en nomment qu'un : c'est le fournisseur que la saisie a exigé. Il ne remplace jamais un tiers,
	 * ni l'absence que l'utilisateur a choisie en retirant le tiers de la fiche, et s'écrit sans `edited`,
	 * comme celui de la lecture, puisqu'il n'a pas été choisi sur la fiche. Un tiers que le SIREN ou le
	 * numéro de TVA de la pièce contredit ne s'écrit pas (`MatchLib::isThirdPartyContradicted()`) : la
	 * fiche signale le désaccord (`getThirdPartiesByCashflow()`).
	 *
	 * Un groupe constaté par la clôture ou extourné par l'ouverture ne donne pas son tiers
	 * (`withoutClosingGroups()`) : les pièces sans fournisseur n'y laissent aucun tiers, et le seul qu'il nomme
	 * est alors celui d'une autre pièce.
	 */
	public static function updateMissingThirdParty(Proof $eProof, array $hashes): void {

		$cThirdParty = self::getThirdPartiesByHashes(self::withoutClosingGroups($hashes));

		if($cThirdParty->count() !== 1) {
			return;
		}

		$eThirdParty = $cThirdParty->first();

		$eProof = Proof::model()
			->select(Proof::getSelection())
			->whereId($eProof)
			->get();

		ProofLib::fillLinks(new \Collection([$eProof]));

		// Ce que la fiche refuse de corriger, un exercice clos par exemple, ne se corrige pas d'office
		if(
			$eProof['thirdParty']->notEmpty() or
			$eProof['edited']->value(Proof::THIRD_PARTY) or
			$eProof->acceptCorrectProperty('thirdParty') === FALSE or
			MatchLib::isThirdPartyContradicted($eProof, $eThirdParty, \structure\Structure::getConnected())
		) {
			return;
		}

		$eProof['thirdParty'] = $eThirdParty;

		ProofLib::update($eProof, ['thirdParty']);

	}

	/**
	 * Les tiers des écritures des opérations bancaires rattachées au justificatif qui le règlent à coup
	 * quasi sûr (`SuggestionLib::isQuasiSure()`), lues par leurs groupes comme au rattachement
	 * (`CashflowLib::create()`). Une proposition n'en fait pas partie : elle se recalcule.
	 */
	public static function getThirdPartiesByCashflow(Proof $eProof): \Collection {

		$cCashflow = \bank\Cashflow::model()
			->select(['id', 'amount', 'date', 'memo', 'name'])
			->whereId('IN', new CashflowModel()->select('cashflow')->whereProof($eProof)->getSql())
			->getCollection();

		$hashes = [];

		foreach($cCashflow as $eCashflow) {

			if(SuggestionLib::isQuasiSure($eProof, $eCashflow)) {
				$hashes = array_merge($hashes, OperationLib::getGroupsByCashflow($eCashflow)->getKeys());
			}

		}

		return self::getThirdPartiesByHashes(array_values(array_unique($hashes)));

	}

	/**
	 * Les tiers distincts que des groupes d'écritures nomment, avec ce qui les identifie, triés par nom.
	 */
	private static function getThirdPartiesByHashes(array $hashes): \Collection {

		if($hashes === []) {
			return new \Collection();
		}

		return \thirdParty\ThirdParty::model()
			->select(['id', 'name', 'siren', 'siret', 'vatNumber'])
			->whereId('IN', new \journal\OperationModel()->select('thirdParty')->whereHash('IN', $hashes)->whereThirdParty('!=', NULL)->getSql())
			->sort(['name' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Un numéro saisi ou lu après le rattachement comble aussi la référence de pièce vide des écritures
	 * déjà justifiées (G2-2) : par le groupe rattaché, par l'opération bancaire ou par la ligne de
	 * caisse. Sans quoi compléter un justificatif rattaché laisserait ses écritures sans pièce à la
	 * clôture.
	 */
	public static function updateMissingDocumentByProof(Proof $eProof): void {
		self::updateMissingDocument($eProof, self::getHashesByProof($eProof));
	}

	/**
	 * Les groupes d'écritures que le justificatif atteint : celui qui lui est rattaché, ceux de ses opérations
	 * bancaires et ceux de ses lignes de caisse.
	 *
	 * @return list<string>
	 */
	private static function getHashesByProof(Proof $eProof): array {

		return array_values(array_unique(array_merge(
			Operation::model()
				->whereProof($eProof)
				->getColumn('hash'),
			new \journal\OperationModel()
				->whereHash('!=', NULL)
				->whereId('IN', new \journal\OperationCashflowModel()
					->select('operation')
					->whereCashflow('IN', new CashflowModel()->select('cashflow')->whereProof($eProof)->getSql('t'))
					->getSql())
				->getColumn('hash'),
			\cash\Cash::model()
				->whereAccountingHash('!=', NULL)
				->whereId('IN', new CashModel()->select('cash')->whereProof($eProof)->getSql())
				->getColumn('accountingHash')
		)));

	}

	/**
	 * Les groupes d'écritures sans ceux que la clôture constate (dettes et créances, charges et produits constatés
	 * d'avance) ni ceux que l'ouverture extourne : ils réunissent plusieurs pièces, et ne disent rien d'une seule.
	 *
	 * @return list<string>
	 */
	private static function withoutClosingGroups(array $hashes): array {

		return array_values(array_filter($hashes, fn(string $hash) => in_array(mb_substr($hash, -1), [
			\journal\JournalSetting::HASH_LETTER_ACCRUAL,
			\journal\JournalSetting::HASH_LETTER_DEFERRAL,
			\journal\JournalSetting::HASH_LETTER_RETAINED,
		], TRUE) === FALSE));

	}

	/**
	 * `$forUpdate`, dans la transaction d'une saisie et en première lecture : la ligne du justificatif se verrouille
	 * avant d'être lue, si bien que deux saisies de la même pièce (le lot et la fiche, ou deux onglets) s'attendent,
	 * et que la seconde voit ce que la première a écrit (`written`, `attached`). La lecture qui suit le verrou reste
	 * simple : sous `FOR UPDATE`, les sous-requêtes de `attached` liraient l'instantané pris avant l'attente.
	 *
	 * Ni `written` ni `attached` ne comptent une constatation contre-passée (`getHashesReversed()`).
	 */
	public static function getProof(int $id, bool $forUpdate = FALSE): Proof {

		if($forUpdate) {
			Proof::model()
				->select('id')
				->whereId($id)
				->getForUpdate();
		}

		$read = fn(array $hashesExcluded): Proof => Proof::model()
			->select(self::getProofSelection($hashesExcluded) + [
				'attached' => ProofLib::getAttachedSql(hashesExcluded: $hashesExcluded),
			])
			->whereId($id)
			->get();

		$eProof = $read([]);

		if($eProof->empty() or $eProof['written'] === FALSE) {
			return $eProof;
		}

		$hashesReversed = self::getHashesReversed($eProof);

		return ($hashesReversed === []) ? $eProof : $read($hashesReversed);

	}

	/**
	 * Les groupes où la clôture d'un exercice a constaté la dette du justificatif, et que l'ouverture du suivant a
	 * contre-passés pour lui. La charge reste à l'exercice clos : dans le suivant, l'extourne et la saisie du paiement
	 * s'annulent. Le justificatif garde son rattachement à ces groupes, qui ne disent plus que son paiement est écrit.
	 *
	 * L'extourne se reconnaît à son groupe, comme à la clôture (`ClosingAccrualLib::getAccrualsBefore()`) : elle manque
	 * avant l'ouverture, et quand le journal des constatations y a été décoché. De la trésorerie à l'engagement, elle ne
	 * porte que les pièces au 408, une dette au 401 attendant son règlement (`OpeningLib::getAccrualManualIds()`). Un
	 * exercice rouvert reçoit encore des écritures : la charge pourrait s'y compter deux fois, et sa constatation compte
	 * jusqu'à ce qu'il soit clos de nouveau.
	 *
	 * @return list<string>
	 */
	private static function getHashesReversed(Proof $eProof): array {

		$hashes = Operation::model()
			->whereProof($eProof)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
			->getColumn('hash');

		if($hashes === []) {
			return [];
		}

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();
		$hashesReversed = [];

		foreach(array_unique($hashes) as $hash) {

			$cOperation = \journal\Operation::model()
				->select(['id', 'hash', 'document', 'accountLabel', 'type', 'amount', 'thirdParty', 'financialYear'])
				->whereHash($hash)
				->getCollection();

			if($cOperation->empty()) {
				continue;
			}

			$eFinancialYear = $cFinancialYear[$cOperation->first()['financialYear']['id']];
			$startDate = date('Y-m-d', strtotime($eFinancialYear['endDate'].' + 1 day'));
			$eFinancialYearNext = $cFinancialYear->find(fn(\financialYear\FinancialYear $e) => $e['startDate'] === $startDate, limit: 1, default: new \financialYear\FinancialYear());

			if($eFinancialYear->isClosed() === FALSE or $eFinancialYearNext->empty()) {
				continue;
			}

			$hasReversal = \journal\Operation::model()
				->whereFinancialYear($eFinancialYearNext)
				->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED)
				->exists();

			if(
				$hasReversal and
				(
					\financialYear\OpeningLib::isReversing($eFinancialYear, $eFinancialYearNext) or
					self::isAccruedWithoutSupplier($eProof, $cOperation)
				)
			) {
				$hashesReversed[] = $hash;
			}

		}

		return $hashesReversed;

	}

	/**
	 * Toutes les dettes du justificatif sont au 408 dans le groupe `$cOperation` d'une clôture, que l'ouverture extourne
	 * même en passant à l'engagement. Deux pièces du même numéro et du même tiers peuvent y être l'une au 401, l'autre au
	 * 408 : rien ne dit laquelle est la sienne, et sa constatation compte.
	 */
	private static function isAccruedWithoutSupplier(Proof $eProof, \Collection $cOperation): bool {

		$eProof->expects(['number', 'fileName', 'thirdParty']);

		$manualIds = \financialYear\OpeningLib::getAccrualManualIds($cOperation);
		$document = $eProof->getDocument();
		$classes = [\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS, ...\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES];

		$cOperationDebt = $cOperation->find(fn(\journal\Operation $eOperation) => (
			$eOperation['document'] === $document and
			$eOperation['thirdParty']->is($eProof['thirdParty']) and
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)
		));

		return ($cOperationDebt->notEmpty() and array_diff($cOperationDebt->getIds(), $manualIds) === []);

	}

	// Une écriture porte le justificatif, hors des constatations contre-passées
	private static function isWritten(Proof $eProof, bool $lock = FALSE): bool {

		$mOperation = Operation::model()->whereProof($eProof);

		if($lock) {
			$mOperation->option('for-update');
		}

		$hashes = $mOperation->getColumn('hash');

		return ($hashes !== [] and array_diff($hashes, self::getHashesReversed($eProof)) !== []);

	}

	/**
	 * `written` sans les constatations contre-passées, pour des justificatifs lus ensemble (`getProofSelection()`). Une
	 * seule lecture cherche ceux qu'une clôture a constatés, et rien ne se lit quand aucun n'est écrit.
	 */
	private static function applyReversed(\Collection $cProof): void {

		$cProofWritten = $cProof->find(fn(Proof $eProof) => $eProof['written']);

		if($cProofWritten->empty()) {
			return;
		}

		$cProofAccrued = Operation::model()
			->whereProof('IN', $cProofWritten)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL)
			->getColumn('proof');

		foreach($cProof as $eProof) {
			if($cProofAccrued->contains(fn(Proof $eProofAccrued) => $eProofAccrued->is($eProof))) {
				$eProof['written'] = self::isWritten($eProof);
			}
		}

	}

	/**
	 * Ce que la fiche lit pour proposer « Créer les écritures comptables » (`isWritable`, `eOperationDocumented`),
	 * posé sur chaque justificatif d'une liste pour le glissé de son rang. La liste ne le décide que pour un
	 * justificatif qui n'est pas rattaché : un justificatif rattaché ne se saisit que par l'opération bancaire qui
	 * attend (`isAttachedBeforeInvoice()`), une dizaine de requêtes par rang, et sa saisie se propose sur la fiche et
	 * dans le glissé de cette opération. Un échéancier non rattaché n'a pas d'échéance prélevée à écrire
	 * (`isInstallmentWritable()`) : la liste l'écarte sans les lectures que la réponse coûterait. L'écriture déjà
	 * passée se cherche en une requête pour toute la liste, et seulement pour les justificatifs qui se saisissent
	 * (`getOperationByNumber()`).
	 */
	public static function fillWritable(\Collection $cProof): void {

		$eStructure = \structure\Structure::getConnected();

		$cProofWritable = new \Collection();

		// Un justificatif en devise se convertit avant de se décider (`convert()`) : les taux des justificatifs que la page
		// décide se lisent ensemble
		$decided = [];
		$dates = [];

		foreach($cProof as $eProof) {

			$decided[$eProof['id']] = (
				$eStructure->canManageAccounting() and
				$eProof['attached'] === FALSE and
				$eProof->assertAttach() and
				$eProof->isPaymentSchedule() === FALSE
			);

			if($decided[$eProof['id']] and $eProof['currency'] !== NULL and $eProof['currency'] !== self::CURRENCY and $eProof['date'] !== NULL) {
				$dates[$eProof['currency']][] = $eProof['date'];
			}

		}

		$exchangeRates = \company\ExchangeRateLib::getByDates($dates);

		foreach($cProof as $eProof) {

			$eProof['isWritable'] = (
				$decided[$eProof['id']] and
				self::isWritable($eStructure, $eProof, self::getFinancialYearForJournal($eProof, $eStructure['eFinancialYear']), exchangeRates: $exchangeRates)
			);

			$eProof['eOperationDocumented'] = new \journal\Operation();

			if($eProof['isWritable'] and $eProof->getNumberDocument() !== NULL and $eProof['thirdParty']->notEmpty()) {
				$cProofWritable[$eProof['id']] = $eProof;
			}

		}

		if($cProofWritable->empty()) {
			return;
		}

		// La première écriture de chaque justificatif, comme `getOperationByNumber()` : une colonne chacun, la pièce et
		// l'exercice comparés par la base (`ProofLib::fillDocumented()`)
		$select = [];

		foreach($cProofWritable as $eProof) {

			$condition = 'm1.document = '.\journal\Operation::model()->format($eProof->getNumberDocument()).' AND m1.thirdParty = '.$eProof['thirdParty']['id'].' AND ('.self::getWrittenSql($eProof).')';

			$select['proof'.$eProof['id']] = new \Sql('MIN(IF('.$condition.', m1.id, NULL))', 'int');

		}

		$eOperation = new \journal\OperationModel()
			->select($select)
			->whereDocument('IN', array_unique($cProofWritable->makeArray(fn(Proof $eProof) => $eProof->getNumberDocument())))
			->whereThirdParty('IN', array_unique($cProofWritable->makeArray(fn(Proof $eProof) => $eProof['thirdParty']['id'])))
			->get();

		foreach($cProofWritable as $eProof) {
			if($eOperation['proof'.$eProof['id']] !== NULL) {
				$eProof['eOperationDocumented'] = new \journal\Operation(['id' => $eOperation['proof'.$eProof['id']]]);
			}
		}

	}

	/**
	 * L'écriture déjà passée pour un justificatif, qui remplace « Créer les écritures comptables » par « Voir
	 * l'écriture » sur sa fiche (R-53) : la première dont la pièce est son numéro et le tiers le sien, là où
	 * `getWrittenSql()` la cherche, un fournisseur pouvant reprendre ses numéros chaque année. Le tiers s'ajoute ici
	 * au numéro, que la conservation regarde sans lui (`ProofLib::fillDocumented()`) : deux fournisseurs peuvent
	 * émettre le même numéro de facture, et proposer de créer une écriture qui manque se répare d'une saisie, alors
	 * qu'un justificatif détruit sous une écriture qui le cite ne se rattrape pas. Sans numéro ou sans tiers, aucune :
	 * le nom du fichier que le point des dettes écrit en pièce ne désigne pas une facture, et un numéro court comme
	 * « 1 » se retrouve sur des centaines d'écritures sans tiers, dont aucune n'est plus la sienne qu'une autre.
	 * Une constatation contre-passée n'en est pas une (`getHashesReversed()`) : le paiement reste à écrire.
	 */
	public static function getOperationByNumber(Proof $eProof): \journal\Operation {

		$eProof->expects(['number', 'thirdParty', 'date']);

		$document = $eProof->getNumberDocument();

		if($document === NULL or $eProof['thirdParty']->empty()) {
			return new \journal\Operation();
		}

		$written = self::getWrittenSql($eProof);

		// Une écriture sans hash, qu'un `NOT IN` écarterait, n'est dans aucun groupe : elle compte
		$read = fn(array $hashesExcluded): \journal\Operation => \journal\Operation::model()
			->select(['id', 'hash'])
			->whereDocument($document)
			->whereThirdParty($eProof['thirdParty'])
			->where($written)
			->or(
				fn() => $this->whereHash(NULL),
				fn() => $this->whereHash('NOT IN', $hashesExcluded),
				if: $hashesExcluded !== []
			)
			->sort(['id' => SORT_ASC])
			->get();

		$eOperation = $read([]);

		if($eOperation->empty() or \journal\OperationLib::isAccrualHash($eOperation['hash']) === FALSE) {
			return $eOperation;
		}

		$hashesReversed = self::getHashesReversed($eProof);

		return ($hashesReversed === []) ? $eOperation : $read($hashesReversed);

	}

	/**
	 * Où une écriture `m1` du numéro et du tiers d'un justificatif le dit déjà écrit : les exercices où sa pièce le
	 * retient (`ProofLib::getDocumentedFinancialYearSql()`), et deux ajouts décidés le 2026-12-22, propres à la
	 * saisie, sans lesquels la charge s'écrirait une seconde fois. La conservation ne les lit pas.
	 * - Tous les exercices de celui de la pièce à celui où cette saisie s'écrirait : une pièce d'un exercice clos
	 *   depuis longtemps a pu être écrite à la main dans l'un d'eux.
	 * - L'achat enregistré avant sa facture, dans les `ProofSetting::WRITTEN_BEFORE_MONTHS` mois qui la précèdent :
	 *   sa charge ou son immobilisation, quel qu'en soit le montant ou le règlement, comme dans un même exercice.
	 *   Un acompte (4091) n'en est pas une, la charge de la pièce reste à écrire.
	 * Une pièce dite à tort déjà écrite se répare d'une saisie au livre-journal, et sa fiche montre l'écriture en cause
	 * (`ProofLib::fillOperationsDocumented()`), alors qu'une charge écrite deux fois se voit mal.
	 */
	public static function getWrittenSql(Proof $eProof): string {

		$sql = ProofLib::getDocumentedFinancialYearSql($eProof);

		if($eProof['date'] === NULL) {
			return $sql;
		}

		$eFinancialYear = ProofLib::getFinancialYear($eProof['date']);
		$eFinancialYearJournal = self::getFinancialYearForJournal($eProof, \structure\Structure::getConnected()['eFinancialYear']);

		if(
			$eFinancialYear->notEmpty() and
			$eFinancialYearJournal->notEmpty() and
			$eFinancialYearJournal['status'] === \financialYear\FinancialYear::OPEN
		) {

			$dates = [$eFinancialYear['startDate'], $eFinancialYearJournal['startDate']];

			$cFinancialYear = \financialYear\FinancialYearLib::getAll()
				->find(fn(\financialYear\FinancialYear $e) => ($e['startDate'] >= min($dates) and $e['startDate'] <= max($dates)));

			$sql .= ' OR m1.financialYear IN ('.implode(', ', $cFinancialYear->getIds()).')';

		}

		$format = fn(string $value) => \journal\Operation::model()->format($value);

		return $sql.' OR (
			m1.date BETWEEN SUBDATE('.$format($eProof['date']).', INTERVAL '.ProofSetting::WRITTEN_BEFORE_MONTHS.' MONTH) AND '.$format($eProof['date']).' AND
			(m1.accountLabel LIKE '.$format(\account\AccountSetting::CHARGE_ACCOUNT_CLASS.'%').' OR m1.accountLabel LIKE '.$format(\account\AccountSetting::ASSET_GENERAL_CLASS.'%').')
		)';

	}

	/**
	 * L'exercice où s'écrit un justificatif : celui de sa date lue quand il est ouvert, même s'il n'est
	 * pas l'exercice affiché (L3-20). Une date lue dans un exercice clos ne s'y écrit pas : l'achat se
	 * constate dans l'exercice du jour quand il est ouvert, plutôt que dans un exercice futur ouvert
	 * d'avance, et dans l'exercice affiché à défaut (L3-24) ; la dette relève de la clôture (L3d). Un
	 * échéancier s'écrit dans l'exercice du prélèvement de l'échéance que la saisie écrit
	 * (getInstallmentCashflow()), jamais dans celui de la date de la pièce.
	 */
	public static function getFinancialYearForJournal(Proof $eProof, \financialYear\FinancialYear $eFinancialYearCurrent): \financialYear\FinancialYear {

		return self::getFinancialYearForInstallment($eProof, $eFinancialYearCurrent, self::getInstallmentCashflow($eProof));

	}

	// L'exercice de getFinancialYearForJournal(), sur l'échéance à écrire déjà lue, vide quand aucune ne l'est
	private static function getFinancialYearForInstallment(Proof $eProof, \financialYear\FinancialYear $eFinancialYearCurrent, \bank\Cashflow $eCashflowInstallment): \financialYear\FinancialYear {

		$dates = $eCashflowInstallment->empty() ? [$eProof['date'], \Clock::date()] : [$eCashflowInstallment['date']];

		foreach($dates as $date) {

			$eFinancialYear = ProofLib::getFinancialYear($date);

			if($eFinancialYear->notEmpty() and $eFinancialYear['status'] === \financialYear\FinancialYear::OPEN) {
				return $eFinancialYear;
			}

		}

		return $eFinancialYearCurrent;

	}

	/**
	 * Une écriture se crée depuis un justificatif d'achat à rattacher qui a ses valeurs, quand le livre
	 * journal de l'exercice accepte une saisie : jamais au livre des recettes, qui ne tient pas la
	 * contrepartie d'une dépense (L3-9). Une vente n'en propose pas : la saisie n'écrit que des charges. Un
	 * mouvement d'espèces non plus, son écriture étant celle de l'opération bancaire (`Proof::isCashMovement()`),
	 * ni un appel de cotisations dont les échéances se confirment, dont le total n'est la charge d'aucune
	 * opération (`Proof::getInstallments()`), ni un paiement d'impôt, qui solde une dette fiscale sans rien
	 * acheter (`Proof::isTaxPayment()`), ni une relance, dont l'achat est celui de la facture qu'elle réclame
	 * (`Proof::isReminder()`), ni un bulletin de paie, dont la charge brute ne se porte pas au net payé
	 * (`Proof::isPayslip()`), ni un relevé bancaire, dont les mouvements partent dans les imports de la banque
	 * (`Proof::isBankStatement()`). Un échéancier se saisit à l'engagement seulement, une échéance prélevée à la
	 * fois (isInstallmentWritable()).
	 * À l'engagement, une facture rattachée à l'opération bancaire qui la règle se saisit encore, tant
	 * que l'opération attend (isAttachedBeforeInvoice()). `$lock` relit sous verrou ce qui le décide, dans
	 * la transaction qui écrit et avant sa première écriture. `$exchangeRates` passe à `convert()` les taux
	 * qu'une liste a lus pour toute sa page.
	 */
	public static function isWritable(\structure\Structure $eStructure, Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock = FALSE, array $exchangeRates = []): bool {

		if($eProof->isBankStatement()) {
			return FALSE;
		}

		$isOpen = self::isJournalOpen($eStructure, $eProof, $eFinancialYear);

		if($eProof->isPaymentSchedule()) {
			return ($isOpen and self::isInstallmentWritable($eProof, $eFinancialYear, $lock));
		}

		$eProofConverted = self::convert($eProof, $exchangeRates);

		return (
			$isOpen and
			$eProof->isCashMovement() === FALSE and
			$eProof->isTaxPayment() === FALSE and
			$eProof->isReminder() === FALSE and
			$eProof->isPayslip() === FALSE and
			$eProof->getInstallments() === NULL and
			self::getFill($eProofConverted, abs($eProofConverted['amount']), self::getType($eProofConverted)) !== NULL and
			(
				($eProof['attached'] === FALSE and $eProof->assertAttach()) or
				self::isAttachedBeforeInvoice($eProof, $eFinancialYear, $lock)
			)
		);

	}

	// Ce que toute saisie depuis un justificatif demande, quelle que soit sa nature (isWritable())
	private static function isJournalOpen(\structure\Structure $eStructure, Proof $eProof, \financialYear\FinancialYear $eFinancialYear): bool {

		$eProof->expects(['attached', 'direction', 'nature', 'amount', 'installments']);

		return (
			$eStructure->canManageAccounting() and
			$eFinancialYear->notEmpty() and
			$eFinancialYear['status'] === \financialYear\FinancialYear::OPEN and
			$eFinancialYear->isCashReceipts() === FALSE and
			$eProof['direction'] === Proof::IN and
			$eProof['amount'] !== NULL
		);

	}

	/**
	 * Au livre des recettes, la pièce n'écrit rien (`isJournalOpen()`) : c'est l'opération bancaire rapprochée qui
	 * entre au livre, à la date du paiement, et son attribution reprend la pièce (`prepareCashflow()`). La fiche
	 * l'ouvre sous les gardes de la route qui l'enregistre (`bank/cashflow:allocate`), dans `$eFinancialYear`,
	 * l'exercice où l'opération s'écrit (`\bank\CashflowLib::getFinancialYear()`). Une vente garde son chemin,
	 * l'import de ventes, dont la facture règle ensuite l'opération : la reprendre ici la compterait deux fois.
	 */
	public static function isAllocatable(Proof $eProof, \bank\Cashflow $eCashflow, \financialYear\FinancialYear $eFinancialYear): bool {

		$eProof->expects(['direction']);
		$eCashflow->expects(['date', 'account' => ['accountNumber']]);

		return (
			$eProof['direction'] === Proof::IN and
			$eFinancialYear->notEmpty() and
			$eFinancialYear->isCashReceipts() and
			$eCashflow['account']['accountNumber'] !== NULL and
			$eCashflow->acceptFinancialYear($eFinancialYear) and
			$eCashflow->acceptAllocate()
		);

	}

	/** Le justificatif n'a aucune valeur incertaine que reprend la ligne du livre (`DOUBTED_AT_ONCE`). */
	public static function isCertain(Proof $eProof): bool {

		foreach(self::DOUBTED_AT_ONCE as $doubt) {

			if($eProof->isDoubted($doubt)) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * Ce qu'écrit au livre le rapprochement d'un justificatif d'achat avec une opération bancaire qui attend
	 * (« Rapprocher et enregistrer ») : la proposition le montre, et l'action le juge de nouveau après le rapprochement,
	 * par cette même méthode. `$cProof` porte les justificatifs de l'opération, celui proposé compris.
	 *
	 * La ligne est celle que le panneau d'attribution aurait remplie (`getOperations()`), sur le compte reçu : le
	 * montant et la TVA de la lecture, la date et le libellé de l'opération. `panel` dit qu'une saisie reste à faire au
	 * panneau, et le geste ne fait alors que rapprocher : plusieurs justificatifs, un montant qui diffère de l'opération, une pièce autoliquidée,
	 * dont la TVA est due par l'acheteur et ne se déduit pas du TTC payé, une trame qui répartit ou décide de la TVA,
	 * un compte hors des charges, une opération sans moyen de paiement, un assujettissement à la TVA que l'exercice
	 * ne dit pas.
	 *
	 * Une page de propositions passe `$accounts`, les comptes habituels de ses tiers lus une fois (`fillAtOnce()`).
	 *
	 * @return array{panel: bool, eAccount: \account\Account, ePattern: \journal\Pattern, input: array, vat: array, vatTotal: float}
	 */
	public static function getAtOnce(\structure\Structure $eStructure, \bank\Cashflow $eCashflow, \Collection $cProof, \financialYear\FinancialYear $eFinancialYear, \account\Account $eAccount, \journal\Pattern $ePattern, \Collection $cConfigurationHistory, ?array $accounts = NULL): array {

		$eCashflow->expects(['amount', 'date', 'type', 'memo', 'suggestedMethod']);

		// L'assujettissement au début de l'exercice dit s'il est renseigné (`FinancialYearLib::isHasVatMissing()`),
		// et celui de la date du paiement, celle des écritures, règle leur TVA
		$hasVat = \structure\ConfigurationLib::getHasVatByHistory($eStructure, $cConfigurationHistory, [$eFinancialYear['startDate'], $eCashflow['date']]);

		$panel = [
			'panel' => TRUE,
			'eAccount' => $eAccount,
			'ePattern' => $ePattern,
			'input' => [],
			'vat' => [],
			'vatTotal' => 0.0,
		];

		if(
			$cProof->count() !== 1 or
			$cProof->first()->isAutoLiquidated() or
			$eAccount->empty() or
			\account\AccountLabelLib::isFromClass($eAccount['class'], (string)\account\AccountSetting::CHARGE_ACCOUNT_CLASS) === FALSE or
			$eCashflow['suggestedMethod']->empty() or
			($ePattern->notEmpty() and self::isPatternAtOnce($ePattern, self::getOperationType($eCashflow)) === FALSE) or
			$hasVat[$eFinancialYear['startDate']] === NULL
		) {
			return $panel;
		}

		$amount = abs($eCashflow['amount']);
		$type = self::getOperationType($eCashflow);

		$proofWriting = self::prepare($cProof, $amount, $type, TRUE, FALSE, $eFinancialYear, $accounts);

		if($proofWriting === NULL or $proofWriting['fill'] !== self::FULL) {
			return $panel;
		}

		$accountLabel = $ePattern->empty() ?
			\account\AccountLabelLib::pad($eAccount['class']) :
			\journal\PatternLib::getLinesLoaded($ePattern)->first()['accountLabel'];

		$cOperation = self::getOperationsByHasVat($proofWriting['eProof'], self::FULL, $amount, $type, $eCashflow->getMemo(), $eCashflow['date'], $eFinancialYear, $hasVat[$eCashflow['date']], $accountLabel);

		$vat = [];

		foreach($cOperation as $eOperation) {

			if($eOperation['vatAmount'] === 0.0) {
				continue;
			}

			// Une TVA lue sous la règle d'un compte qui n'en déduit pas (0 %, hors champ) serait refusée à l'écriture
			// (`OperationLib::manageVat()`) : le panneau laisse choisir entre le compte et la TVA
			if(
				$eOperation['vatRule'] !== \journal\Operation::VAT_STD_DEDUCTIBLE and
				($eOperation['vatRule'] !== \journal\Operation::VAT_STD or $eOperation['account']['vatClass'] === NULL)
			) {
				return $panel;
			}

			$vat[] = ['rate' => $eOperation['vatRate'], 'amount' => $eOperation['vatAmount']];

		}

		return [
			'panel' => FALSE,
			'eAccount' => $eAccount,
			'ePattern' => $ePattern,
			'input' => self::getAllocateInput($cOperation, $eCashflow, $eFinancialYear),
			'vat' => $vat,
			'vatTotal' => round(array_sum(array_column($vat, 'amount')), 2),
		];

	}

	/**
	 * Le compte que propose la ligne d'un rapprochement au livre, avec la trame d'où il vient : la seule trame du
	 * tiers, sinon son compte habituel, sinon le 60, le compte que le livre propose d'office à une dépense venue de
	 * la banque (`\journal\CashReceiptsBookLib::DEFAULT_ACCOUNTS`). `$patterns` et `$accounts` sont lus pour toute
	 * la page (`\journal\PatternLib::getByThirdParties()`, `\bank\CashflowLib::suggestChargeAccountsByThirdParties()`), et le
	 * compte se lit dans le plan mémoïsé de l'exercice, sans requête.
	 *
	 * @return array{eAccount: \account\Account, ePattern: \journal\Pattern}
	 */
	public static function getAccountAtOnce(Proof $eProof, array $patterns, array $accounts, \financialYear\FinancialYear $eFinancialYear): array {

		$eProof->expects(['thirdParty']);

		$thirdParty = $eProof['thirdParty']->empty() ? NULL : $eProof['thirdParty']['id'];

		if($thirdParty !== NULL and isset($patterns[$thirdParty])) {

			$ePattern = $patterns[$thirdParty];
			$cPatternLine = \journal\PatternLib::getLinesLoaded($ePattern);

			return [
				'eAccount' => ($cPatternLine->count() === 1) ? \account\AccountLib::askByClassOrParent($cPatternLine->first()['accountLabel'], $eFinancialYear) : new \account\Account(),
				'ePattern' => $ePattern,
			];

		}

		$accountLabel = ($thirdParty !== NULL and isset($accounts[$thirdParty])) ?
			$accounts[$thirdParty] :
			\account\AccountLabelLib::pad((string)\account\AccountSetting::CHARGE_BUY_ACCOUNT_CLASS);

		return [
			'eAccount' => \account\AccountLib::askByClassOrParent($accountLabel, $eFinancialYear),
			'ePattern' => new \journal\Pattern(),
		];

	}

	/**
	 * Ce que la proposition d'une opération bancaire écrit au livre, posé en `allocate` sur chaque proposition :
	 * `NULL` quand elle ne fait que rapprocher, sinon ce que rend `getAtOnce()`, augmenté de l'exercice. La page
	 * juge le justificatif proposé avec ceux déjà rattachés à l'opération, comme l'action après le rapprochement.
	 * Toutes les lectures se font pour la page entière. `$accountsPosted`, indexé par proposition, porte les comptes
	 * que la barre de sélection a repris des lignes (`applyAccountPosted()`).
	 */
	public static function fillAtOnce(\structure\Structure $eStructure, \Collection $cSuggestion, array $accountsPosted = []): void {

		$cSuggestionCashflow = $cSuggestion->find(fn(Suggestion $eSuggestion) => $eSuggestion['source'] === Suggestion::CASHFLOW, clone: FALSE);

		foreach($cSuggestion as $eSuggestion) {
			$eSuggestion['allocate'] = NULL;
		}

		if($cSuggestionCashflow->empty() or $eStructure->canManageAccounting() === FALSE) {
			return;
		}

		$cashflows = $cSuggestionCashflow->getColumnCollection('cashflow')->getIds();

		$cCashflow = \bank\CashflowLib::getByIds($cashflows, \bank\Cashflow::getSelection(), index: 'id');
		$cProofProposed = Proof::model()
			->select(self::getProofSelection())
			->whereId('IN', $cSuggestionCashflow->getColumnCollection('proof')->getIds())
			->getCollection(index: 'id');
		$proofsAttached = self::getProofsByCashflows($cashflows);

		$accounts = \bank\CashflowLib::suggestChargeAccountsByThirdParties($cProofProposed->getColumnCollection('thirdParty')->getIds());
		$cConfigurationHistory = \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat');

		$patternsByFinancialYear = [];

		foreach($cSuggestionCashflow as $eSuggestion) {

			if(
				$cCashflow->offsetExists($eSuggestion['cashflow']['id']) === FALSE or
				$cProofProposed->offsetExists($eSuggestion['proof']['id']) === FALSE
			) {
				continue;
			}

			$eCashflow = $cCashflow[$eSuggestion['cashflow']['id']];
			$eProof = $cProofProposed[$eSuggestion['proof']['id']];
			$eFinancialYear = \bank\CashflowLib::getFinancialYear($eCashflow, new \financialYear\FinancialYear(), \financialYear\FinancialYearLib::getAll());

			if(
				self::isAllocatable($eProof, $eCashflow, $eFinancialYear) === FALSE or
				self::isCertain($eProof) === FALSE
			) {
				continue;
			}

			$patternsByFinancialYear[$eFinancialYear['id']] ??= \journal\PatternLib::getByThirdParties($cProofProposed->getColumnCollection('thirdParty')->getIds(), $eFinancialYear);

			$cProof = clone ($proofsAttached[$eCashflow['id']] ?? new \Collection());
			$cProof[$eProof['id']] = $eProof;

			$proposed = self::getAccountAtOnce($eProof, $patternsByFinancialYear[$eFinancialYear['id']], $accounts, $eFinancialYear);
			$proposed = self::applyAccountPosted($proposed, $accountsPosted[$eSuggestion['id']] ?? '', $eFinancialYear);

			$eSuggestion['allocate'] = self::getAtOnce($eStructure, $eCashflow, $cProof, $eFinancialYear, $proposed['eAccount'], $proposed['ePattern'], $cConfigurationHistory, $accounts) + [
				'eFinancialYear' => $eFinancialYear,
			];

		}

	}

	/**
	 * « Rapprocher et enregistrer », après le rapprochement de la proposition et dans la transaction de l'appelant :
	 * l'opération s'écrit d'après le justificatif (`getAtOnce()`), jugée de nouveau sur ses justificatifs relus.
	 * `$account` est le numéro posté, qui remplace le compte que la proposition montrait, et la trame d'où il
	 * venait ne sert plus. Rend `FALSE` quand l'opération demande une saisie que le geste ne fait pas : l'appelant
	 * annule alors tout, rapprochement compris, puisque le geste n'existe que pour une ligne écrite d'un clic.
	 */
	public static function allocateAtOnce(\structure\Structure $eStructure, Proof $eProof, Suggestion $eSuggestion, string $account): bool {

		if(
			$eSuggestion['source'] !== Suggestion::CASHFLOW or
			$eStructure->canManageAccounting() === FALSE or
			$eStructure->usesAccounting() === FALSE
		) {
			return FALSE;
		}

		$eCashflow = \bank\CashflowLib::getById($eSuggestion['cashflow']['id']);
		$eFinancialYear = \bank\CashflowLib::getFinancialYear($eCashflow, $eStructure['eFinancialYear'], $eStructure['cFinancialYear']);

		$cProof = self::getProofsByCashflows([$eCashflow['id']])[$eCashflow['id']] ?? new \Collection();

		if($cProof->offsetExists($eProof['id']) === FALSE) {
			return FALSE;
		}

		$eProofRead = $cProof[$eProof['id']];

		if(
			self::isAllocatable($eProofRead, $eCashflow, $eFinancialYear) === FALSE or
			self::isCertain($eProofRead) === FALSE
		) {
			return FALSE;
		}

		$thirdParties = $eProofRead['thirdParty']->empty() ? [] : [$eProofRead['thirdParty']['id']];
		$accounts = \bank\CashflowLib::suggestChargeAccountsByThirdParties($thirdParties);
		$proposed = self::getAccountAtOnce($eProofRead, \journal\PatternLib::getByThirdParties($thirdParties, $eFinancialYear), $accounts, $eFinancialYear);

		['eAccount' => $eAccount, 'ePattern' => $ePattern] = self::applyAccountPosted($proposed, $account, $eFinancialYear);

		$atOnce = self::getAtOnce($eStructure, $eCashflow, $cProof, $eFinancialYear, $eAccount, $ePattern, \structure\ConfigurationHistoryLib::getByField($eStructure, 'hasVat'), $accounts);

		if($atOnce['panel']) {
			return FALSE;
		}

		\bank\CashflowLib::getImportData($eCashflow);

		\bank\CashflowLib::allocate($eStructure, $eCashflow, $eFinancialYear, $atOnce['input'], ($eCashflow->canProofStatus() and $eCashflow->acceptWithoutProof()), $atOnce['input']);

		if($ePattern->notEmpty()) {
			\journal\PatternLib::incrementUsed($ePattern);
		}

		return TRUE;

	}

	/**
	 * Le compte posté depuis la ligne remplace celui que la proposition montrait, et la trame d'où il venait ne sert
	 * plus. Le champ du compte poste un numéro, que le plan de l'exercice du paiement résout ; au-delà de la longueur
	 * d'un libellé de compte, plus aucun chiffre ne désigne un compte.
	 *
	 * @param array{eAccount: \account\Account, ePattern: \journal\Pattern} $proposed
	 * @return array{eAccount: \account\Account, ePattern: \journal\Pattern}
	 */
	private static function applyAccountPosted(array $proposed, string $account, \financialYear\FinancialYear $eFinancialYear): array {

		if($account === '') {
			return $proposed;
		}

		$eAccountPosted = \account\AccountLib::getLongestPrefix(mb_substr($account, 0, \account\AccountLabelLib::ACCOUNT_LABEL_SIZE), $eFinancialYear);

		if($eAccountPosted->is($proposed['eAccount'])) {
			return $proposed;
		}

		return ['eAccount' => $eAccountPosted, 'ePattern' => new \journal\Pattern()];

	}

	/**
	 * « Rapprocher et enregistrer » sur les lignes cochées de la page des rapprochements : chaque proposition se
	 * juge comme sa ligne (`fillAtOnce()`), avec le compte que la ligne montrait. Un refus nomme l'opération en cause,
	 * qu'elle ne s'écrive pas d'un clic ou qu'elle soit cochée deux fois : deux justificatifs rapprochés d'une même
	 * opération en font une saisie au panneau. Rend les propositions indexées par opération bancaire, dans l'ordre
	 * des opérations, celui où le lot les écrit, chacune avec son opération lue.
	 */
	public static function checkAtOnceCollection(\structure\Structure $eStructure, \Collection $cSuggestion, array $accountsPosted): \Collection {

		if($cSuggestion->find(fn(Suggestion $eSuggestion) => $eSuggestion['source'] !== Suggestion::CASHFLOW)->notEmpty()) {
			throw new \NotExpectedAction('Source');
		}

		self::fillAtOnce($eStructure, $cSuggestion, $accountsPosted);

		$cCashflow = \bank\CashflowLib::getByIds($cSuggestion->getColumnCollection('cashflow')->getIds(), \bank\Cashflow::getSelection(), index: 'id');

		$cSuggestionByCashflow = new \Collection();

		foreach($cSuggestion as $eSuggestion) {

			$eCashflow = $cCashflow[$eSuggestion['cashflow']['id']];

			if($cSuggestionByCashflow->offsetExists($eCashflow['id'])) {
				\Fail::log('Proof::allocateCollection.sameCashflow', [$eCashflow]);
				continue;
			}

			if($eSuggestion['allocate'] === NULL or $eSuggestion['allocate']['panel']) {
				\Fail::log('Proof::allocateCollection.atOnce', [$eCashflow]);
			}

			$eSuggestion['cashflow'] = $eCashflow;
			$cSuggestionByCashflow[$eCashflow['id']] = $eSuggestion;

		}

		return $cSuggestionByCashflow->sort(['cashflow' => ['id' => SORT_ASC]]);

	}

	/**
	 * Une trame qui porte tout le montant sur un seul compte, dans le sens de l'opération, et laisse la TVA à la
	 * pièce : seul son compte compte alors, et la ligne s'écrit sans le panneau.
	 */
	private static function isPatternAtOnce(\journal\Pattern $ePattern, string $type): bool {

		if(\journal\PatternLib::isSplit($ePattern)) {
			return FALSE;
		}

		$cPatternLine = \journal\PatternLib::getLinesLoaded($ePattern);

		if($cPatternLine->count() !== 1) {
			return FALSE;
		}

		$ePatternLine = $cPatternLine->first();

		return (
			$ePatternLine['type'] === $type and
			$ePatternLine['vatRate'] === NULL and
			$ePatternLine['vatCoefficient'] === NULL and
			$ePatternLine['vatRule'] === NULL
		);

	}

	/**
	 * Les écritures proposées, au format de la grille que poste le panneau d'attribution
	 * (`\journal\OperationLib::prepareOperations()`), avec le moyen de paiement que le panneau propose d'office.
	 */
	public static function getAllocateInput(\Collection $cOperation, \bank\Cashflow $eCashflow, \financialYear\FinancialYear $eFinancialYear): array {

		$eJournalCode = \journal\OperationLib::getJournalCodeByDefault($cOperation, $eFinancialYear);

		$input = [
			'financialYear' => $eFinancialYear['id'],
			'paymentDate' => $eCashflow['date'],
			'paymentMethod' => $eCashflow['suggestedMethod']->empty() ? NULL : $eCashflow['suggestedMethod']['id'],
			'journalCode' => $eJournalCode->empty() ? NULL : $eJournalCode['id'],
		];

		foreach(array_values($cOperation->getArrayCopy()) as $index => $eOperation) {
			$input['date'][$index] = $eOperation['date'];
			$input['accountNumber'][$index] = $eOperation['accountNumber'];
			$input['accountLabel'][$index] = $eOperation['accountLabel'];
			$input['description'][$index] = $eOperation['description'];
			$input['document'][$index] = $eOperation['document'] ?? '';
			$input['thirdParty'][$index] = $eOperation['thirdParty']->empty() ? '' : $eOperation['thirdParty']['id'];
			$input['type'][$index] = $eOperation['type'];
			$input['amount'][$index] = $eOperation['amount'];
			$input['vatRate'][$index] = $eOperation['vatRate'];
			$input['vatValue'][$index] = $eOperation['vatAmount'];
			$input['vatRule'][$index] = $eOperation['vatRule'];
		}

		return $input;

	}

	/**
	 * Une facture rattachée à l'opération bancaire qui la règle se saisit encore tant qu'aucune écriture
	 * ne porte le justificatif. À l'engagement, elle s'inscrit au 401 avant que l'opération ne la règle :
	 * il faut un fournisseur nommé, un 401 au plan, une opération qui attend, aucune facture électronique
	 * appariée et aucune facture de sa pièce qui attende déjà son règlement (`getOpenInvoice()`). En
	 * trésorerie, il n'y a pas de 401 : la charge ne s'écrit que contre l'opération elle-même, et seulement
	 * quand elle se propose en payeur. Une ligne de caisse ou une opération déjà écrite ferment la saisie :
	 * elle doublerait une charge.
	 */
	private static function isAttachedBeforeInvoice(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock): bool {

		$eProof->expects(['nature', 'thirdParty', 'invoicing']);

		if(\preaccounting\BankLib::isInvoiceProof($eProof) === FALSE) {
			return FALSE;
		}

		$isAccrual = $eFinancialYear->isAccrualEnabled();

		// Apparié à une facture électronique, le justificatif s'écrit par l'import de celle-ci, qui en est la source
		if(
			$isAccrual and (
				$eProof['thirdParty']->empty() or
				$eProof['invoicing']->notEmpty() or
				\account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $eFinancialYear)->empty()
			)
		) {
			return FALSE;
		}

		$mCash = Cash::model()->whereProof($eProof);

		if($lock) {
			self::lockProof($eProof, $isAccrual);
			$mCash->option('for-update');
		}

		if(self::isWritten($eProof, $lock) or $mCash->exists()) {
			return FALSE;
		}

		if($isAccrual === FALSE) {
			return self::getCashflowPayment($eProof, $eFinancialYear, $lock)['eCashflow']->notEmpty();
		}

		$cCashflow = self::getAttachedCashflows($eProof, $lock);

		if(
			$cCashflow->empty() or
			$cCashflow->find(fn(\bank\Cashflow $eCashflow) => (
				$eCashflow['status'] !== \bank\Cashflow::WAITING or
				$eCashflow['reconciliationStatus'] !== NULL
			))->notEmpty()
		) {
			return FALSE;
		}

		$eOperationOpen = self::getOpenInvoice($eProof, $lock);

		return ($eOperationOpen->empty() or $eOperationOpen['isDocument'] === FALSE);

	}

	/**
	 * Les verrous d'une saisie depuis le justificatif, avant ceux de ses écritures et de ses opérations
	 * bancaires. La ligne du justificatif d'abord : elle sérialise deux saisies, ou une saisie et un
	 * détachement (CashflowLib::lockDeleteWritten()), avant les verrous d'intervalle que posent les lectures
	 * suivantes. Puis, à l'engagement, celle du fournisseur : deux factures du même tiers écrivent leur 401
	 * dans le même intervalle que verrouille `getOpenInvoice()`, et l'attribution prend le tiers avant
	 * l'opération bancaire (`CashflowLib::lockSupplierDebt()`), dans l'ordre suivi ici.
	 */
	private static function lockProof(Proof $eProof, bool $withSupplier): void {

		Proof::model()
			->select('id')
			->whereId($eProof['id'])
			->option('for-update')
			->get();

		if($withSupplier) {

			\thirdParty\ThirdParty::model()
				->select('id')
				->whereId($eProof['thirdParty']['id'])
				->option('for-update')
				->get();

		}

	}

	/**
	 * Un échéancier se saisit à l'engagement, une échéance prélevée à la fois : la charge au 401 de son
	 * fournisseur, puis son règlement par l'opération qui la prélève (PCG, art. 1214-40 ; choix du produit
	 * décidé le 2026-11-23). Il faut des échéances qui font encore le total, un fournisseur nommé, un 401 au
	 * plan, aucune facture électronique appariée, aucune ligne de caisse rattachée, qui doublerait la charge,
	 * et une échéance à écrire (getInstallmentCashflow()). En trésorerie, sans 401, l'échéance reste une
	 * charge directe de l'opération. Les verrous suivent l'ordre d'isAttachedBeforeInvoice() : justificatif,
	 * fournisseur, puis opérations : l'échéance se lit donc après les deux premiers.
	 */
	private static function isInstallmentWritable(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock): bool {

		return (
			self::isInstallmentOpen($eProof, $eFinancialYear, $lock) and
			self::isInstallmentFilled($eProof, self::getInstallmentCashflow($eProof, $lock))
		);

	}

	// Ce qu'isInstallmentWritable() demande à l'échéancier lui-même, avant de lire l'échéance à écrire
	private static function isInstallmentOpen(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock): bool {

		$eProof->expects(['thirdParty', 'invoicing']);

		// Le plan comptable se lit avec l'exercice de chaque compte (`Account::getSelection()`), celui que la
		// sélection des opérations a déjà lu : une lecture de plus, une seule fois par exercice (`AccountLib::deferred()`)
		if(
			$eFinancialYear->isAccrualEnabled() === FALSE or
			$eProof->getInstallments() === NULL or
			$eProof['thirdParty']->empty() or
			$eProof['invoicing']->notEmpty() or
			\account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $eFinancialYear)->empty()
		) {
			return FALSE;
		}

		$mCash = Cash::model()->whereProof($eProof);

		if($lock) {
			self::lockProof($eProof, TRUE);
			$mCash->option('for-update');
		}

		return ($mCash->exists() === FALSE);

	}

	// Une échéance est à écrire (`$eCashflow`, vide sinon), et ses écritures se remplissent (getFill())
	private static function isInstallmentFilled(Proof $eProof, \bank\Cashflow $eCashflow): bool {

		if($eCashflow->empty()) {
			return FALSE;
		}

		$eProofInstallment = self::convertInstallment($eProof, $eCashflow);

		return (self::getFill($eProofInstallment, abs($eProofInstallment['amount']), self::getType($eProofInstallment)) !== NULL);

	}

	/**
	 * L'opération bancaire qui prélève l'échéance qu'une saisie de l'échéancier écrit, vide quand aucune
	 * n'est à écrire : parmi les opérations rattachées qui règlent une échéance
	 * (`SuggestionLib::getInstallmentIndex()`), par date puis par identifiant, la première qui attend encore,
	 * datée dans un exercice ouvert à l'engagement. Une opération déjà attribuée a réglé son échéance, écrite
	 * ici ou en charge directe, et une seconde opération sur la même échéance n'en règle aucune autre. Une
	 * opération d'un exercice clos est passée : elle ne s'y écrirait plus, et bloquerait les suivantes pour
	 * toujours. Celle qui attend sans pouvoir régler son échéance (getCashflowPayment()) bloque les
	 * suivantes, que l'écran ne propose qu'après elle (décidé le 2026-11-27). Elle se déduit des seuls liens
	 * en base, jamais d'un identifiant posté, et `$lock` en relit les lignes sous verrou.
	 */
	public static function getInstallmentCashflow(Proof $eProof, bool $lock = FALSE): \bank\Cashflow {

		if($eProof->isPaymentSchedule() === FALSE or $eProof->getInstallments() === NULL) {
			return new \bank\Cashflow();
		}

		$cCashflow = self::getAttachedCashflows($eProof, $lock);
		$cCashflow->sort(['date' => SORT_ASC, 'id' => SORT_ASC]);

		$indexes = [];

		foreach($cCashflow as $eCashflow) {

			$index = SuggestionLib::getInstallmentIndex($eProof, $eCashflow['date'], $eCashflow['amount']);

			if($index === NULL or in_array($index, $indexes, TRUE)) {
				continue;
			}

			$indexes[] = $index;

			$eFinancialYear = ProofLib::getFinancialYear($eCashflow['date']);

			if(
				$eCashflow['status'] === \bank\Cashflow::WAITING and
				$eFinancialYear->notEmpty() and
				$eFinancialYear['status'] === \financialYear\FinancialYear::OPEN and
				$eFinancialYear->isAccrualEnabled()
			) {
				return $eCashflow;
			}

		}

		return new \bank\Cashflow();

	}

	/**
	 * La copie d'un échéancier que la saisie écrit pour l'échéance prélevée par `$eCashflow` : son montant, en
	 * euros, et sa date, celle du prélèvement, que la charge, le 401 et le règlement reprennent dans un seul
	 * exercice (décidé le 2026-11-27). Jamais le total de l'échéancier. Elle ne porte plus d'échéances, et
	 * aucune écriture passée : le justificatif en porte une par échéance déjà écrite, et celle-ci attend
	 * encore. La nature reste, et avec elle l'absence de TVA déductible écrite sur la foi du seul échéancier
	 * (CGI, art. 271, II ; `getRates()`).
	 */
	public static function convertInstallment(Proof $eProof, \bank\Cashflow $eCashflow): Proof {

		$eCashflow->expects(['amount', 'date']);

		$eProofInstallment = clone $eProof;
		$eProofInstallment['amount'] = round(abs($eCashflow['amount']), 2);
		$eProofInstallment['date'] = $eCashflow['date'];
		$eProofInstallment['currency'] = self::CURRENCY;
		$eProofInstallment['installments'] = NULL;
		$eProofInstallment['written'] = FALSE;

		return $eProofInstallment;

	}

	/**
	 * La facture du fournisseur qui attend déjà son règlement au montant du justificatif
	 * (`BankLib::getOpenInvoice()`) : par sa pièce, c'est la même, et la fiche ne la saisit pas une seconde
	 * fois ; par son seul montant, c'est un doute, que la fiche nomme sans laisser l'opération la régler.
	 */
	private static function getOpenInvoice(Proof $eProof, bool $lock): \journal\Operation {

		$eProof->expects(['number', 'thirdParty']);

		$eProofConverted = self::convert($eProof);
		$eThirdParty = \thirdParty\ThirdPartyLib::getById($eProof['thirdParty']['id'], ['id', 'supplierAccountNumber']);

		return \preaccounting\BankLib::getOpenInvoice($eThirdParty, $eProofConverted['amount'], self::getSupplierType($eProofConverted), $eProof->getNumberDocument(), $lock);

	}

	/**
	 * Les opérations bancaires du justificatif, lues à part de ses liens pour que `$lock` verrouille leurs
	 * lignes : c'est leur statut que la saisie et l'attribution se disputent. Lues entières, l'opération qui
	 * paie passant ensuite à prepareOperations(), qui en écrit la banque.
	 */
	private static function getAttachedCashflows(Proof $eProof, bool $lock): \Collection {

		$m = \bank\Cashflow::model()
			->select(\bank\Cashflow::getSelection())
			->whereId('IN', new CashflowModel()->select('cashflow')->whereProof($eProof)->getSql());

		if($lock) {
			$m->option('for-update');
		}

		return $m->getCollection();

	}

	/**
	 * L'opération bancaire rattachée qui peut payer la facture dans la même saisie (`eCashflow`), et
	 * sinon pourquoi elle ne le peut pas (`absence`, NULL quand aucune opération n'est rattachée), avec
	 * l'opération lue (`eCashflowAttached`), dont l'écran dit l'écart. Elle se déduit du seul
	 * lien en base, jamais d'un identifiant posté. Elle paie quand rien ne reste à arbitrer : seule à
	 * porter ce seul justificatif, encore à attribuer, dans le sens du paiement, du même montant au centime
	 * (Q4, un écart se règle depuis l'opération), avec des montants lus qui tombent juste, un mode de
	 * règlement connu, que l'écriture de banque exige, et une date dans l'exercice ouvert où s'écrit la
	 * facture. `$lock` relit tout cela sous verrou, dans la transaction qui écrit. Pour un échéancier, seule
	 * compte l'opération qui prélève l'échéance à écrire (getInstallmentCashflow()), jugée sur cette échéance.
	 */
	public static function getCashflowPayment(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock = FALSE): array {

		$eProof->expects(['amount', 'date']);

		if($eProof->isPaymentSchedule()) {
			return self::getInstallmentPayment($eProof, $eFinancialYear, $lock, self::getInstallmentCashflow($eProof, $lock));
		}

		return self::getPayment($eProof, $eFinancialYear, $lock, self::getAttachedCashflows($eProof, $lock));

	}

	// Le règlement de getCashflowPayment() pour l'échéance d'un échéancier déjà lue, vide quand aucune n'est à écrire
	private static function getInstallmentPayment(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock, \bank\Cashflow $eCashflowInstallment): array {

		if($eCashflowInstallment->empty()) {
			return self::getPayment($eProof, $eFinancialYear, $lock, new \Collection());
		}

		return self::getPayment(self::convertInstallment($eProof, $eCashflowInstallment), $eFinancialYear, $lock, new \Collection([$eCashflowInstallment]));

	}

	// Le règlement de getCashflowPayment(), jugé sur les opérations `$cCashflow` déjà lues
	private static function getPayment(Proof $eProof, \financialYear\FinancialYear $eFinancialYear, bool $lock, \Collection $cCashflow): array {

		if($cCashflow->empty()) {
			return ['eCashflow' => new \bank\Cashflow(), 'eCashflowAttached' => new \bank\Cashflow(), 'absence' => NULL, 'eOperationOpen' => new \journal\Operation()];
		}

		$eCashflow = $cCashflow->first();
		$eOperationOpen = $eFinancialYear->isAccrualEnabled() ? self::getOpenInvoice($eProof, $lock) : new \journal\Operation();
		$eProofConverted = self::convert($eProof);
		$amount = abs($eProofConverted['amount']);

		if(
			$cCashflow->count() > 1 or
			Cashflow::model()->whereCashflow($eCashflow)->whereProof('!=', $eProof)->exists()
		) {
			$absence = self::ABSENCE_SEVERAL;
		} else if($eCashflow['status'] !== \bank\Cashflow::WAITING or $eCashflow['reconciliationStatus'] !== NULL) {
			$absence = self::ABSENCE_ALLOCATED;
		} else if($eCashflow['type'] !== self::getCashflowType($eProofConverted)) {
			$absence = self::ABSENCE_DIRECTION;
		} else if(round(abs($eCashflow['amount']) * 100) !== round($amount * 100)) {
			$absence = self::ABSENCE_AMOUNT;
		} else if(self::getFill($eProofConverted, $amount, self::getType($eProofConverted)) !== self::FULL) {
			$absence = self::ABSENCE_LINES;
		} else if($eCashflow['suggestedMethod']->empty()) {
			$absence = self::ABSENCE_METHOD;
		} else if(ProofLib::getFinancialYear($eCashflow['date'])->is($eFinancialYear) === FALSE or $eFinancialYear['status'] !== \financialYear\FinancialYear::OPEN) {
			$absence = self::ABSENCE_FINANCIAL_YEAR;
		} else if($eOperationOpen->notEmpty()) {
			$absence = self::ABSENCE_OPEN_INVOICE;
		} else {
			return ['eCashflow' => $eCashflow, 'eCashflowAttached' => $eCashflow, 'absence' => NULL, 'eOperationOpen' => $eOperationOpen];
		}

		return ['eCashflow' => new \bank\Cashflow(), 'eCashflowAttached' => $eCashflow, 'absence' => $absence, 'eOperationOpen' => $eOperationOpen];

	}

	// Le sens de l'opération bancaire qui paie : un débit pour une facture, un crédit pour un avoir remboursé
	private static function getCashflowType(Proof $eProof): string {

		return match(self::getType($eProof)) {
			\journal\Operation::DEBIT => \bank\Cashflow::DEBIT,
			\journal\Operation::CREDIT => \bank\Cashflow::CREDIT,
		};

	}

	/**
	 * La saisie d'un justificatif payé de sa poche : la contrepartie au compte de celui qui a payé, choisi
	 * dans « Payé par », puis les écritures de charge. La date ne se reprend que dans l'exercice
	 * de la saisie, dont le formulaire refuserait une autre.
	 */
	public static function prepareJournal(Proof $eProof, \financialYear\FinancialYear $eFinancialYear): array {

		$payment = $eProof['attached']
			? self::getCashflowPayment($eProof, $eFinancialYear)
			: ['eCashflow' => new \bank\Cashflow(), 'eCashflowAttached' => new \bank\Cashflow(), 'absence' => NULL, 'eOperationOpen' => new \journal\Operation()];

		$eCashflowPayment = $payment['eCashflow'];

		$isInstallment = $eProof->isPaymentSchedule();
		$eCashflowInstallment = $isInstallment ? self::getInstallmentCashflow($eProof) : new \bank\Cashflow();

		if($eCashflowInstallment->notEmpty()) {
			$eProof = self::convertInstallment($eProof, $eCashflowInstallment);
		}

		$eProof = self::convert($eProof);

		$type = self::getType($eProof);
		$amount = abs($eProof['amount']);

		$proofWriting = self::prepare(new \Collection([$eProof]), $amount, $type, TRUE, FALSE, $eFinancialYear);

		$accrual = $eFinancialYear->isAccrualEnabled();

		// En trésorerie, la charge payée par l'opération s'écrit à la date de l'opération, avec sa banque
		if($eCashflowPayment->notEmpty() and $accrual === FALSE) {
			$date = $eCashflowPayment['date'];
		} else {
			$date = ($eProof['date'] !== NULL and $eProof['date'] >= $eFinancialYear['startDate'] and $eProof['date'] <= $eFinancialYear['endDate']) ? $eProof['date'] : NULL;
		}

		$description = self::getDescription($eProof);

		// Hors de tout exercice ouvert, la date de la pièce serait refusée au paiement par un associé : « Payé le » reste à remplir
		$proofWriting['paidAt'] = ($date === NULL) ? NULL : $eProof['date'];
		$proofWriting['dateClosed'] = ($eProof['date'] !== NULL and $date === NULL and ProofLib::isClosedDate($eProof['date']));
		$proofWriting['kind'] = WithoutProofLib::getKind($eFinancialYear);
		$proofWriting['credit'] = ($type === \journal\Operation::CREDIT);
		$proofWriting['accrual'] = $accrual;
		$proofWriting['cAccountPayer'] = self::getPayers($proofWriting['kind'], $eFinancialYear);
		$proofWriting['withAssociate'] = ($proofWriting['kind'] !== WithoutProofLib::INDIVIDUAL);
		$proofWriting['eCashflowPayment'] = $eCashflowPayment;
		$proofWriting['eCashflowAttached'] = $payment['eCashflowAttached'];
		$proofWriting['cashflowAbsence'] = $payment['absence'];
		$proofWriting['eOperationOpen'] = $payment['eOperationOpen'];

		// Rattachée à l'opération bancaire, la facture se règle par elle : un autre payeur doublerait la
		// charge que l'opération passera. À l'engagement, elle reste due au fournisseur tant que l'opération
		// ne la règle pas (Q1), et en trésorerie, sans 401, l'opération seule la paie (Q3).
		if($eProof['attached']) {
			$proofWriting['cAccountPayer'] = $accrual
				? $proofWriting['cAccountPayer']->find(fn(\account\Account $eAccount) => $eAccount['class'] === \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS)
				: new \Collection();
			$proofWriting['withAssociate'] = FALSE;
		}

		$proofWriting['hasAssociate'] = $proofWriting['cAccountPayer']->find(fn($eAccount) => \account\AccountLib::isAssociateClass($eAccount['class'], $eFinancialYear))->notEmpty();
		$proofWriting['associatePayers'] = self::getAssociatePayers($proofWriting);
		$proofWriting['associateSettlement'] = self::isAssociateSettlement($eFinancialYear, $eProof, self::ASSOCIATE);
		$proofWriting['isInstallment'] = $isInstallment;

		// L'échéance ne s'écrit qu'avec son règlement : au 401 seul, l'opération qui attend la proposerait de
		// nouveau à la saisie suivante, et la charge compterait deux fois (checkJournal())
		if($eCashflowPayment->notEmpty()) {
			$proofWriting['payer'] = self::CASHFLOW;
		} else if($isInstallment) {
			$proofWriting['payer'] = NULL;
		} else {
			$proofWriting['payer'] = self::getPayerDefault($proofWriting['cAccountPayer']);
		}

		$proofWriting['cOperationCharge'] = self::getOperations($eProof, $proofWriting['fill'], $amount, $type, $description, $date, $eFinancialYear);

		$cOperation = new \Collection();

		// Le payeur ouvre la grille : on y lit d'abord le total dû, que les écritures suivantes ventilent.
		// En trésorerie, l'opération porte elle-même la banque, et la grille n'a pas de payeur.
		if($proofWriting['payer'] !== self::CASHFLOW or $accrual) {
			$cOperation[] = self::getPayerOperation($proofWriting, $proofWriting['payer'], $proofWriting['cOperationCharge'], $eFinancialYear);
		}

		foreach($proofWriting['cOperationCharge'] as $eOperation) {
			$cOperation[] = $eOperation;
		}

		$proofWriting['cOperation'] = $cOperation;

		return $proofWriting;

	}

	/**
	 * Ce que la saisie ouverte depuis le justificatif peut écrire, jugé dans la transaction et avant sa
	 * première écriture : le justificatif doit toujours se saisir, et l'opération qui le paie toujours le
	 * payer, relus sous verrou, faute de quoi une saisie concurrente ou un rapprochement survenu depuis
	 * l'ouverture doublerait la charge. C'est l'entrée postée qui se juge, pas le choix « Payé par » de
	 * l'écran. Rattaché à une opération bancaire, le justificatif ne s'écrit ni sur la banque, que
	 * l'opération pose elle-même, ni sur un autre payeur. À l'engagement, la facture va au compte de son
	 * fournisseur, dans le sens de la dette, et du montant de l'opération quand celle-ci la règle dans la
	 * même saisie. En trésorerie, l'opération seule la paie, sans autre contrepartie.
	 *
	 * Payé par un associé, la saisie se juge aussi sur « Payé le » (checkAssociatePayer()).
	 *
	 * `$forUpdate` pour la saisie, qui ouvre sa transaction avant ce jugement : le justificatif s'y verrouille en
	 * première lecture (getProof()). L'aperçu du lot juge sans écrire, hors de toute transaction, où un verrou
	 * n'est pas possible ; la saisie de chaque pièce le rejuge ensuite sous le sien.
	 *
	 * @return array{eProof: Proof, eFinancialYear: \financialYear\FinancialYear, eCashflow: \bank\Cashflow, paidAt: ?string, eFinancialYearPaid: \financialYear\FinancialYear, isAssociateSettlement: bool}
	 */
	public static function checkJournal(\structure\Structure $eStructure, int $proofId, ?string $paidBy, array $input, bool $forUpdate = FALSE): array {

		$eProof = self::getProof($proofId, forUpdate: $forUpdate);

		if($eProof->empty()) {
			throw new \NotExpectedAction('Proof not writable');
		}

		$eFinancialYear = self::getFinancialYearForJournal($eProof, $eStructure['eFinancialYear']);
		$checked = [
			'eProof' => $eProof,
			'eFinancialYear' => $eFinancialYear,
			'eCashflow' => new \bank\Cashflow(),
			'paidAt' => NULL,
			'eFinancialYearPaid' => new \financialYear\FinancialYear(),
			'isAssociateSettlement' => FALSE,
		];

		if(self::isWritable($eStructure, $eProof, $eFinancialYear, lock: TRUE) === FALSE) {
			\journal\Operation::fail('proof.notWritable');
			return $checked;
		}

		$isCashflowPayer = ($paidBy === self::CASHFLOW);
		$isInstallment = $eProof->isPaymentSchedule();

		if($isInstallment and $isCashflowPayer === FALSE) {
			\journal\Operation::fail('paidBy.installment');
			return $checked;
		}

		if($isCashflowPayer) {

			$checked['eCashflow'] = self::getCashflowPayment($eProof, $eFinancialYear, lock: TRUE)['eCashflow'];

			if($checked['eCashflow']->empty()) {
				\journal\Operation::fail('paidBy.cashflowGone');
				return $checked;
			}

		}

		if(self::isAssociatePayer($paidBy)) {
			return self::checkAssociatePayer($checked, $paidBy, $input);
		}

		if($eProof['attached'] === FALSE) {
			return $checked;
		}

		$accrual = $eFinancialYear->isAccrualEnabled();

		if($accrual === FALSE and $isCashflowPayer === FALSE) {
			\journal\Operation::fail('paidBy.cashflowAttached');
			return $checked;
		}

		['hasRefused' => $hasRefused, 'supplierCents' => $supplierCents] = self::readSupplierLines($eProof, self::getClassesRefused($eFinancialYear), $input);

		if($accrual) {

			if($hasRefused or $supplierCents === NULL) {
				\journal\Operation::fail('paidBy.supplierAttached');
			} else if($isInstallment and self::isInstallmentChanged($checked['eCashflow'], $supplierCents, $input)) {
				\journal\Operation::fail('paidBy.installmentChanged');
			} else if($isCashflowPayer and $supplierCents !== (int)round(abs($checked['eCashflow']['amount']) * 100)) {
				\journal\Operation::fail('paidBy.cashflowAmount');
			}

		} else if($hasRefused) {
			\journal\Operation::fail('paidBy.cashflowAttached');
		}

		return $checked;

	}

	/**
	 * L'échéance que la grille postée écrit n'est plus celle que la saisie déduit sous verrou : une autre
	 * saisie l'a écrite depuis l'ouverture de l'écran, et la suivante, souvent du même montant, ne se
	 * reconnaît qu'à sa date. Chaque ligne porte la date du prélèvement, et le 401 son montant.
	 */
	private static function isInstallmentChanged(\bank\Cashflow $eCashflow, int $supplierCents, array $input): bool {

		if($supplierCents !== (int)round(abs($eCashflow['amount']) * 100)) {
			return TRUE;
		}

		foreach(var_filter($input['date'] ?? [], 'array') as $date) {

			if($date !== $eCashflow['date']) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * « Payé par » un associé. Un justificatif rattaché se règle par son opération bancaire, que l'associé
	 * paierait une seconde fois. « Payé le » tombe dans un exercice ouvert du même type de comptabilité,
	 * qui reçoit le règlement à l'engagement et l'écriture entière en trésorerie ; il peut précéder la
	 * pièce, quand l'associé a avancé la somme. À l'engagement, la facture va au 401 de son fournisseur,
	 * dans le sens de la dette, sans autre payeur dans la grille ; sans fournisseur ou sans 401 au plan,
	 * aucun compte ne porte la dette jusqu'au règlement, qui ne peut donc pas venir un autre jour que la
	 * pièce. En trésorerie, « Payé le » date l'écriture, et une grille datée d'un autre jour est refusée
	 * plutôt que redatée sans le dire.
	 */
	private static function checkAssociatePayer(array $checked, ?string $paidBy, array $input): array {

		$eProof = $checked['eProof'];
		$eFinancialYear = $checked['eFinancialYear'];
		$accrual = $eFinancialYear->isAccrualEnabled();
		$credit = (self::getType(self::convert($eProof)) === \journal\Operation::CREDIT);

		// Le POST est contournable : un compte courant n'est accepté que parmi ceux que « Payé par » propose dans
		// l'exercice de la pièce (getPayers()), où getAssociateAccount() le retrouve
		if(
			$paidBy !== self::ASSOCIATE and
			self::getPayers(WithoutProofLib::getKind($eFinancialYear), $eFinancialYear)->offsetExists($paidBy) === FALSE
		) {
			throw new \NotExpectedAction('Payer');
		}

		if($eProof['attached']) {
			\journal\Operation::fail($accrual ? 'paidBy.supplierAttached' : 'paidBy.cashflowAttached');
			return $checked;
		}

		// Laissé vide, « Payé le » reprend la date de la pièce, sa valeur par défaut ; hors d'un exercice ouvert, la personne le remplit
		$paidAtInput = var_filter($input['paidAt'] ?? NULL, '?string') ?: NULL;
		$paidAt = $paidAtInput ?? $eProof['date'];

		if($paidAt === NULL or \util\DateLib::isValid($paidAt) === FALSE) {
			\journal\Operation::fail('paidAt.check', [$credit]);
			return $checked;
		}

		$eFinancialYearPaid = \financialYear\FinancialYearLib::getOpenFinancialYearByDate($paidAt);

		if($eFinancialYearPaid->empty()) {
			\journal\Operation::fail(($paidAtInput === NULL) ? 'paidAt.check' : 'paidAt.financialYear', [$credit]);
			return $checked;
		}

		if($eFinancialYearPaid->isCashReceipts() or $eFinancialYearPaid->isAccrualEnabled() !== $accrual) {
			\journal\Operation::fail('paidAt.regime', [$credit]);
			return $checked;
		}

		// Le compte courant de l'associé s'écrit dans l'exercice de « Payé le » (getAssociateAccount()), et c'est la
		// forme de cet exercice qui l'admet : une entreprise individuelle n'a pas d'associé (PCG, art. 1214-45). « Un
		// associé » qu'aucun des deux exercices ne propose est un POST contourné.
		if(WithoutProofLib::getKind($eFinancialYearPaid) === WithoutProofLib::INDIVIDUAL) {

			if($paidBy === self::ASSOCIATE and WithoutProofLib::getKind($eFinancialYear) === WithoutProofLib::INDIVIDUAL) {
				throw new \NotExpectedAction('Payer');
			}

			\journal\Operation::fail('paidAt.legalCategory', [$credit]);
			return $checked;

		}

		$checked['paidAt'] = $paidAt;
		$checked['eFinancialYearPaid'] = $eFinancialYearPaid;
		$checked['isAssociateSettlement'] = self::isAssociateSettlement($eFinancialYear, $eProof, $paidBy);

		if($accrual === FALSE) {

			foreach(var_filter($input['date'] ?? [], 'array') as $date) {

				if($date !== $paidAt) {
					\journal\Operation::fail('paidAt.date', [$credit]);
					break;
				}

			}

			return $checked;

		}

		if($checked['isAssociateSettlement'] === FALSE) {

			if($paidAt !== $eProof['date']) {
				\journal\Operation::fail($eProof['thirdParty']->empty() ? 'paidAt.thirdParty' : 'paidAt.supplierAccount', [$credit]);
			}

			return $checked;

		}

		$classesRefused = self::getClassesRefused($eFinancialYear);
		$classesRefused[] = \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS;

		['hasRefused' => $hasRefused, 'supplierCents' => $supplierCents] = self::readSupplierLines($eProof, $classesRefused, $input);

		if($hasRefused or $supplierCents === NULL) {
			\journal\Operation::fail('paidAt.supplier', [$credit]);
		}

		return $checked;

	}

	/**
	 * Les comptes qu'une saisie réglée ailleurs que dans la grille n'y écrit pas : les autres payeurs et la
	 * banque. À l'engagement, le 401 du fournisseur reste, la facture lui étant due ; en trésorerie, aucun
	 * compte fournisseur ne porte de dette.
	 */
	private static function getClassesRefused(\financialYear\FinancialYear $eFinancialYear): array {

		$classesRefused = self::getPayers(WithoutProofLib::getKind($eFinancialYear), $eFinancialYear)->getColumn('class');
		$classesRefused[] = \account\AccountSetting::BANK_ACCOUNT_CLASS;

		if($eFinancialYear->isAccrualEnabled()) {
			return array_values(array_diff($classesRefused, [\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS]));
		}

		return array_merge($classesRefused, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES);

	}

	/**
	 * Ce que l'entrée postée écrit au fournisseur du justificatif, dans le sens de la dette, en centimes, ou
	 * NULL sans aucune ligne à lui, et si elle écrit un compte refusé.
	 *
	 * @return array{hasRefused: bool, supplierCents: ?int}
	 */
	private static function readSupplierLines(Proof $eProof, array $classesRefused, array $input): array {

		$typeSupplier = self::getSupplierType(self::convert($eProof));

		$accountLabels = var_filter($input['accountLabel'] ?? [], 'array');
		$accountNumbers = var_filter($input['accountNumber'] ?? [], 'array');
		$thirdParties = var_filter($input['thirdParty'] ?? [], 'array');
		$types = var_filter($input['type'] ?? [], 'array');
		$amounts = var_filter($input['amount'] ?? [], 'array');

		$hasRefused = FALSE;
		$supplierCents = NULL;

		foreach(array_keys($amounts) as $index) {

			// Le libellé porte le sous-compte quand la grille en a choisi un, le numéro sinon
			$account = (string)($accountLabels[$index] ?? '') ?: (string)($accountNumbers[$index] ?? '');

			if(\account\AccountLabelLib::isFromClasses($account, $classesRefused)) {
				$hasRefused = TRUE;
			} else if(
				\account\AccountLabelLib::isFromClasses($account, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES) and
				(int)($thirdParties[$index] ?? 0) === $eProof['thirdParty']['id'] and
				($types[$index] ?? NULL) === $typeSupplier
			) {
				$supplierCents = ($supplierCents ?? 0) + (int)round((float)$amounts[$index] * 100);
			}

		}

		return ['hasRefused' => $hasRefused, 'supplierCents' => $supplierCents];

	}

	/**
	 * La trame choisie dans la saisie ouverte depuis le justificatif, sans rien écrire. La pièce garde son
	 * TTC, sa TVA par taux, son tiers, sa date et son payeur ; la trame ne donne que les comptes, les
	 * libellés et le coefficient de TVA non déductible, appliqué à la TVA lue (décidé le 2026-11-12). Un
	 * refus passe par la chaîne d'erreur, sur le champ de la trame, et laisse les écritures de la pièce.
	 *
	 * @return array{cOperationCharge: \Collection, vatGap: ?array}
	 */
	public static function applyPattern(array $proofWriting, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$computed = self::computePattern($proofWriting, $ePattern, $eFinancialYear);

		if($computed['refusal'] !== NULL) {

			[$refusal, $arguments] = $computed['refusal'];
			\journal\Pattern::fail($refusal, $arguments, wrapper: 'patternChoice');

			return ['cOperationCharge' => $proofWriting['cOperationCharge'], 'vatGap' => NULL];

		}

		return ['cOperationCharge' => $computed['cOperationCharge'], 'vatGap' => $computed['vatGap']];

	}

	/**
	 * La trame choisie depuis le justificatif, comme `applyPattern()`, à ceci près qu'une trame d'une ligne qui
	 * autoliquide vaut l'interrupteur « TVA autoliquidée » de la fiche (décidé le 2026-12-14) : un achat qui ne
	 * porte aucune TVA et n'est pas autoliquidé le devient, enregistré sur la pièce, et les écritures suivent.
	 * Une trame refusée ne bascule rien, et la grille revient à la pièce telle qu'elle est en base. Une trame qui
	 * répartit ne bascule pas la pièce : elle dit l'autoliquidation ligne par ligne, et refuse une pièce autoliquidée.
	 * `proofWriting` est la saisie de la pièce telle que ce choix la laisse.
	 *
	 * @return array{cOperationCharge: \Collection, vatGap: ?array, proofWriting: array}
	 */
	public static function choosePattern(\structure\Structure $eStructure, Proof $eProof, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$chosen = self::computeChosenPattern($eStructure, $eProof, $ePattern, $eFinancialYear);

		if($chosen['refusal'] !== NULL) {

			[$refusal, $arguments] = $chosen['refusal'];
			\journal\Pattern::fail($refusal, $arguments, wrapper: 'patternChoice');

			return ['cOperationCharge' => $chosen['cOperationCharge'], 'vatGap' => NULL, 'proofWriting' => $chosen['proofWriting']];

		}

		if($chosen['eProofAutoLiquidated']->notEmpty()) {

			// `edited` part avec la mention, comme de la fiche : une relecture de la pièce ne la réécrit plus
			ProofLib::update($chosen['eProofAutoLiquidated'], $chosen['properties']);

			// Supprimé depuis sa lecture, rien n'a été écrit, et le journal n'en garde rien
			if(Proof::model()->whereId($eProof)->exists() === FALSE) {
				throw new \FailAction('proof\File::proof.deleted');
			}

			// Une correction de ce que le document porte, comme l'interrupteur de la fiche
			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_PROOF_CORRECT, ['proof' => $chosen['eProofAutoLiquidated'], 'eOld' => $eProof, 'properties' => ['vatAutoLiquidation']]);

		}

		return ['cOperationCharge' => $chosen['cOperationCharge'], 'vatGap' => $chosen['vatGap'], 'proofWriting' => $chosen['proofWriting']];

	}

	/**
	 * Ce que `choosePattern()` décide, sans rien écrire ni rien dire : le refus de la trame, les écritures de
	 * charge, l'écart de TVA, et la pièce passée autoliquidée avec les propriétés construites pour l'enregistrer
	 * (vide quand la trame ne la bascule pas ou se refuse). `proofWriting` est la saisie de la pièce telle que
	 * la trame la lit. La vérification d'une écriture de plusieurs pièces s'en sert avant que rien ne s'écrive.
	 *
	 * @return array{refusal: ?array, cOperationCharge: \Collection, vatGap: ?array, eProofAutoLiquidated: Proof, properties: array, proofWriting: array}
	 */
	public static function computeChosenPattern(\structure\Structure $eStructure, Proof $eProof, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$properties = new \PropertyList('update');
		$eProofAutoLiquidated = self::buildPatternAutoLiquidation($eProof, $ePattern, $properties);

		$proofWriting = self::prepareJournal($eProofAutoLiquidated->empty() ? $eProof : $eProofAutoLiquidated, $eFinancialYear);
		$computed = self::computePattern($proofWriting, $ePattern, $eFinancialYear);

		// Une trame refusée ne bascule rien, et la grille revient à la pièce telle qu'elle est en base
		if($computed['refusal'] !== NULL) {

			if($eProofAutoLiquidated->notEmpty()) {
				$proofWriting = self::prepareJournal($eProof, $eFinancialYear);
			}

			return [
				'refusal' => $computed['refusal'],
				'cOperationCharge' => $proofWriting['cOperationCharge'],
				'vatGap' => NULL,
				'eProofAutoLiquidated' => new Proof(),
				'properties' => [],
				'proofWriting' => $proofWriting,
			];

		}

		return [
			'refusal' => NULL,
			'cOperationCharge' => $computed['cOperationCharge'],
			'vatGap' => $computed['vatGap'],
			'eProofAutoLiquidated' => $eProofAutoLiquidated,
			'properties' => $properties->getBuilt(),
			'proofWriting' => $proofWriting,
		];

	}

	/**
	 * Une copie de l'achat passé autoliquidé par la trame, ou un élément vide quand la trame ne le bascule pas.
	 * Une vente, ou une pièce qui porte une TVA facturée, ne bascule pas : elle ne devient pas autoliquidée
	 * (`Proof::isAutoLiquidated()`). Seule la mention se construit : la TVA de la pièce est déjà nulle ou non
	 * lue, et une facture payée avant d'être reçue, rattachée, ne laisse plus corriger sa TVA lue
	 * (`Proof::acceptCorrectProperty()`), quand la mention ne change rien de ce que le paiement couvre.
	 */
	private static function buildPatternAutoLiquidation(Proof $eProof, \journal\Pattern $ePattern, \PropertyList $properties): Proof {

		if(
			$ePattern->empty() or
			$ePattern['status'] !== \journal\Pattern::ACTIVE or
			\journal\PatternLib::getLinesLoaded($ePattern)->empty() or
			\journal\PatternLib::isSplit($ePattern) or
			$eProof['vatAutoLiquidation']
		) {
			return new Proof();
		}

		$ePatternLine = \journal\PatternLib::getLinesLoaded($ePattern)->find(fn(\journal\PatternLine $e) => $e['amountMode'] === \journal\PatternLine::FULL)->first();

		if($ePatternLine['vatRule'] !== \journal\PatternLine::VAT_AUTO_LIQUIDATION) {
			return new Proof();
		}

		$eProofAutoLiquidated = clone $eProof;
		$eProofAutoLiquidated->build(['vatAutoLiquidation'], ['vatAutoLiquidation' => '1'], $properties);

		return $eProofAutoLiquidated->isAutoLiquidated() ? $eProofAutoLiquidated : new Proof();

	}

	/**
	 * À l'enregistrement, une trame appliquée avec un écart de TVA bloque tant que la TVA de la grille ne
	 * vaut pas celle que le justificatif donne à cette trame. La trame se rejoue ici, le client ne disant
	 * rien de l'écart. Une trame qui se refuserait aujourd'hui ne bloque rien : la grille postée se juge
	 * alors comme une saisie sans trame, que `checkJournal()` et `prepareOperations()` contrôlent déjà.
	 */
	public static function checkPatternVat(\structure\Structure $eStructure, Proof $eProof, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear, array $input): void {

		if($ePattern->empty()) {
			return;
		}

		$computed = self::computePattern(self::prepareJournal($eProof, $eFinancialYear), $ePattern, $eFinancialYear);

		if($computed['refusal'] !== NULL or $computed['vatGap'] === NULL) {
			return;
		}

		$posted = array_sum(array_map(fn($vat) => (int)round((float)$vat * 100), var_filter($input['vatValue'] ?? [], 'array')));

		if($posted !== (int)round($computed['vatTarget'] * 100)) {
			\journal\Pattern::fail('patternVatGapUnsolved', [
				'vat' => round($posted / 100, 2),
				'expected' => $computed['vatTarget'],
			], wrapper: 'patternChoice');
		}

	}

	/**
	 * Le calcul de `applyPattern()`, avec le refus rendu plutôt que levé : le contrôle de l'enregistrement
	 * le rejoue sans vouloir ses refus. `vatTarget` est la TVA déductible que la grille doit porter une fois
	 * l'écart corrigé.
	 *
	 * @return array{refusal: ?array, cOperationCharge: \Collection, vatGap: ?array, vatTarget: ?float}
	 */
	private static function computePattern(array $proofWriting, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$computed = ['refusal' => NULL, 'cOperationCharge' => $proofWriting['cOperationCharge'], 'vatGap' => NULL, 'vatTarget' => NULL];

		if($ePattern->empty()) {
			return $computed;
		}

		$eProof = $proofWriting['eProof'];

		// Une trame désactivée sort de la liste mais reste postable, comme dans `PatternLib::apply()`
		if($ePattern['status'] !== \journal\Pattern::ACTIVE) {
			$computed['refusal'] = ['patternInactive', []];
		} else if(\journal\PatternLib::getLinesLoaded($ePattern)->empty()) {
			$computed['refusal'] = ['patternEmpty', []];
		} else if(\journal\PatternLib::hasMissingAccount($ePattern, $eFinancialYear)) {
			$computed['refusal'] = ['patternMissingAccount', []];
		} else if($proofWriting['fill'] === self::WRITTEN) {
			$computed['refusal'] = ['patternProofWritten', []];
		} else if($proofWriting['fill'] !== self::FULL) {
			$computed['refusal'] = ['patternProofUnreliable', []];
		} else if(\journal\PatternLib::isSplit($ePattern)) {
			$computed = self::computePatternSplit($proofWriting, $ePattern, $eFinancialYear) + $computed;
		} else {
			$computed = self::computePatternSimple($proofWriting, $ePattern, $eFinancialYear) + $computed;
		}

		return $computed;

	}

	/**
	 * Une trame qui porte tout le montant sur un compte s'applique à chaque taux lu : les écritures de la
	 * pièce se rebâtissent au compte de sa ligne, autoliquidation comprise, et la TVA lue de chaque taux se
	 * déduit au coefficient de la ligne, la part non déduite allant au complément de TVA. Le taux et la
	 * règle de TVA de la ligne ne comptent pas, la pièce les donnant. Une ligne sans TVA du tout se refuse
	 * sur une pièce qui en porte, et, pour une structure assujettie, une ligne à TVA en partie non
	 * déductible sur une pièce autoliquidée (décidé le 2026-11-12) : l'autoliquidation s'y écrit due et
	 * déduite sur la même ligne et au même montant, la grille ne sait pas y écrire une TVA due plus grande
	 * que la TVA déduite. En franchise, la TVA autoliquidée est due sans être déduite, et le coefficient
	 * n'y change rien.
	 */
	private static function computePatternSimple(array $proofWriting, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$eProof = $proofWriting['eProof'];
		$eOperationFirst = $proofWriting['cOperationCharge']->first();

		$cPatternLine = \journal\PatternLib::getLinesLoaded($ePattern);
		$ePatternLine = $cPatternLine->find(fn(\journal\PatternLine $e) => $e['amountMode'] === \journal\PatternLine::FULL)->first();
		$ePatternLineComplement = $cPatternLine->find(fn(\journal\PatternLine $e) => $e['amountMode'] === \journal\PatternLine::VAT_COMPLEMENT)->first() ?? $ePatternLine;

		$type = self::getType($eProof);

		$cOperation = self::getOperations($eProof, self::FULL, abs($eProof['amount']), $type, self::getDescription($eProof), $eOperationFirst['date'], $eFinancialYear, $ePatternLine['accountLabel']);

		$cOperationTaxed = $cOperation->find(fn(\journal\Operation $e) => $e['vatAmount'] > 0.0);

		if($ePatternLine['vatCoefficient'] === NULL and $cOperationTaxed->notEmpty()) {
			return ['refusal' => ['patternWithoutVat', []]];
		}

		// Inconnu à la date, NULL : la ligne garde alors la règle de son compte (`getOperation()`)
		$hasVat = \structure\ConfigurationLib::getConfigurationForDate(\structure\Structure::getConnected(), 'hasVat', $eOperationFirst['date'] ?? $eFinancialYear['endDate']);

		if($hasVat === TRUE and $eProof->isAutoLiquidated() and $ePatternLine['vatCoefficient'] !== NULL and $ePatternLine['vatCoefficient'] < 100) {
			return ['refusal' => ['patternAutoLiquidationCoefficient', []]];
		}

		$complement = 0.0;

		foreach($cOperation as $eOperation) {

			// La TVA due d'une autoliquidation en franchise a son propre compte, que la trame ne remplace pas
			if(\account\AccountLabelLib::isFromClass((string)$eOperation['accountLabel'], \account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS)) {
				continue;
			}

			$eOperation['description'] = $ePatternLine['description'] ?? $eOperation['description'];

			// Une ligne autoliquidée garde un TTC égal à son HT, que le calcul du coefficient récrirait
			if(
				$ePatternLine['vatCoefficient'] === NULL or
				$eOperation['vatAmount'] <= 0.0 or
				($eOperation['vatRule'] ?? NULL) === \journal\Operation::VAT_AUTO_LIQUIDATION
			) {
				continue;
			}

			$vat = round($eOperation['vatAmount'] * $ePatternLine['vatCoefficient'] / 100, 2);

			$complement = round($complement + $eOperation['vatAmount'] - $vat, 2);

			$eOperation['vatAmount'] = $vat;
			$eOperation['amountIncludingVAT'] = round($eOperation['amount'] + $vat, 2);

		}

		if($complement > 0.0) {

			$eOperationComplement = self::getOperation($eProof, $ePatternLineComplement['accountLabel'], $type, $complement, NULL, NULL, $ePatternLineComplement['description'] ?? self::getDescription($eProof), $eOperationFirst['date'], $eFinancialYear, $hasVat);
			$eOperationComplement['vatAmount'] = 0.0;

			$cOperation[] = $eOperationComplement;

		}

		return ['cOperationCharge' => $cOperation];

	}

	/**
	 * Une trame qui répartit ne s'applique qu'à une pièce à un seul taux, ou sans TVA, et ni autoliquidée
	 * (décidé le 2026-11-12) : rien sur la pièce ne dit comment répartir chaque taux. Ses lignes taxées
	 * prennent le taux lu, et la TVA qu'elle en tire se compare à la TVA lue, qui vaut 0 quand aucun taux
	 * n'est lu. Au-delà de `PATTERN_VAT_GAP`, elle est refusée ; en deçà, elle s'applique et l'écart se
	 * corrige à la main (`checkPatternVat()`). Une trame dont aucune ligne ne porte de TVA se refuse sur une
	 * pièce qui en porte, comme une trame d'une ligne : l'écart n'en dirait que le montant.
	 */
	private static function computePatternSplit(array $proofWriting, \journal\Pattern $ePattern, \financialYear\FinancialYear $eFinancialYear): array {

		$eProof = $proofWriting['eProof'];
		$eOperationFirst = $proofWriting['cOperationCharge']->first();

		if($eProof->isAutoLiquidated()) {
			return ['refusal' => ['patternAutoLiquidation', []]];
		}

		$date = $eOperationFirst['date'];
		$dateComputed = $date ?? $eFinancialYear['endDate'];
		$hasVat = \structure\ConfigurationLib::getHasVatByDate(\structure\Structure::getConnected(), $dateComputed);

		$rates = $hasVat ? self::getRates($eProof) : [];
		$ratesRead = array_values(array_unique(array_column($rates, 'rate')));

		if(count($ratesRead) > 1) {
			return ['refusal' => ['patternSeveralRates', []]];
		}

		// Un échéancier se lit à 0 % (`getRateKeptDefault()`) : ses lignes taxées le prennent au lieu du taux de la
		// trame, et le gardent au choix d'un autre compte
		if($ratesRead !== []) {
			$rateRead = $ratesRead[0];
		} else if($hasVat and $eProof->isPaymentSchedule()) {
			$rateRead = 0.0;
		} else {
			$rateRead = NULL;
		}
		$vatRead = round(array_sum(array_column($rates, 'amount')), 2);
		$amount = abs($eProof['amount']);

		$cPatternLineTaxed = \journal\PatternLib::getLinesLoaded($ePattern)->find(fn(\journal\PatternLine $e) => $e['vatCoefficient'] !== NULL and $e['amountMode'] !== \journal\PatternLine::VAT_COMPLEMENT);

		if($vatRead > 0.0 and $cPatternLineTaxed->empty()) {
			return ['refusal' => ['patternWithoutVat', []]];
		}

		// Les lignes se recopient au taux lu sur une copie de la trame, que `PatternLib` lit telle quelle
		$cPatternLineRead = new \Collection();

		foreach(\journal\PatternLib::getLinesLoaded($ePattern) as $id => $ePatternLine) {

			$ePatternLineRead = clone $ePatternLine;

			if($rateRead !== NULL and $ePatternLine['vatCoefficient'] !== NULL and $ePatternLine['amountMode'] !== \journal\PatternLine::VAT_COMPLEMENT) {
				$ePatternLineRead['vatRate'] = $rateRead;
			}

			$cPatternLineRead[$id] = $ePatternLineRead;

		}

		$ePatternRead = clone $ePattern;
		$ePatternRead['cPatternLine'] = $cPatternLineRead;

		$fixedTotal = \journal\PatternLib::getFixedTotal($ePatternRead, $hasVat);

		if($fixedTotal > 0 and $fixedTotal >= $amount) {
			return ['refusal' => ['patternOverflow', ['fixed' => $fixedTotal, 'amount' => $amount]]];
		}

		$vatPattern = \journal\PatternLib::getVatTotal($ePatternRead, $amount, $hasVat);
		$gap = round($vatPattern - $vatRead, 2);

		if(abs($gap) > self::PATTERN_VAT_GAP) {
			return ['refusal' => ['patternVatGap', ['vat' => $vatPattern, 'read' => $vatRead]]];
		}

		$description = self::getDescription($eProof);
		$type = self::getType($eProof);

		$cOperation = \journal\PatternLib::toOperations($ePatternRead, $amount, $description, $dateComputed, $eFinancialYear, $hasVat);

		foreach($cOperation as $eOperation) {

			$eOperation['fromPattern'] = TRUE;
			$eOperation['thirdParty'] = $eProof['thirdParty'];
			$eOperation['document'] = $eProof->getNumberDocument();
			$eOperation['date'] = $date;

			// Une trame d'achat se lit au débit : sur un avoir, toutes ses lignes changent de sens
			if($type === \journal\Operation::CREDIT) {
				$eOperation['type'] = match($eOperation['type']) {
					\journal\Operation::DEBIT => \journal\Operation::CREDIT,
					\journal\Operation::CREDIT => \journal\Operation::DEBIT,
				};
			}

			// Le taux gardé est celui de la pièce, qui ne vaut que pour une écriture taxée, ni la part privée ni le complément de TVA
			if($rateRead !== NULL and $eOperation->offsetExists('vatRate')) {
				$eOperation['vatKept'] = \journal\Operation::VAT_KEPT_RATE;
			}

		}

		$computed = ['cOperationCharge' => $cOperation];

		if($gap !== 0.0) {

			$computed['vatGap'] = ['vat' => $vatPattern, 'read' => $vatRead];
			$computed['vatTarget'] = round(\journal\PatternLib::toOperations($ePatternRead, $amount, $description, $dateComputed, $eFinancialYear, $hasVat, $vatRead)->sum(fn(\journal\Operation $e) => $e['vatAmount'] ?? 0.0), 2);

		}

		return $computed;

	}

	/**
	 * Le panneau d'attribution, à l'engagement, quand la charge directe ne se passe pas sur l'opération
	 * (`\preaccounting\BankLib::getChargeRefusal()`) : rien n'est repris du justificatif, et l'écran dit
	 * pourquoi. Une pièce déjà écrite garde son constat, qui dit déjà que rien n'est repris. Quand seule
	 * la facture arrête la charge, l'écran mène à sa fiche, si elle s'y saisit. Un échéancier porte une
	 * écriture par échéance déjà écrite, et son constat ne dit rien de l'échéance que règle `$eCashflow` :
	 * l'écran mène à sa fiche quand cette échéance est celle que la saisie écrit (getInstallmentCashflow()), et
	 * dit qu'une autre opération l'a déjà prélevée quand c'est le cas (`isInstallmentTaken`, lu sur
	 * `$eCashflow['installmentTaken']`, que `\preaccounting\BankLib::getChargeRefusal()` vient de poser), et si
	 * les rejets de ces prélèvements sont déjà tous écrits (`isInstallmentRejected`, lu sur `$eCashflow['installmentRejected']`).
	 * La date de la facture peut faire douter de son enregistrement d'abord au compte du fournisseur (`isYearDoubted`,
	 * `\bank\WritingAlertLib::isYearDoubted()`) : l'écran ne l'annonce pas, la case de l'enregistrement dira quoi vérifier.
	 */
	public static function applyChargeRefusal(\structure\Structure $eStructure, ?array $proofWriting, ?string $refusal, \bank\Cashflow $eCashflow): ?array {

		if($proofWriting === NULL or $refusal === NULL) {
			return $proofWriting;
		}

		$isSchedule = ($refusal === \preaccounting\BankLib::REASON_PROOF_SCHEDULE);

		if($isSchedule === FALSE and $proofWriting['fill'] === self::WRITTEN) {
			return $proofWriting;
		}

		$isWritable = FALSE;
		$isCashflowPayer = FALSE;

		if(
			$refusal === \preaccounting\BankLib::REASON_PROOF_INVOICE or
			($isSchedule and $proofWriting['cProof']->count() === 1)
		) {

			$eProof = self::getProof($proofWriting['eProof']['id']);

			// L'échéance à écrire se lit une fois pour le panneau : l'exercice, la saisie et le règlement la jugent tous trois.
			// Hors verrou : le panneau n'écrit rien, et la saisie la relit sous verrou (checkJournal())
			$eCashflowInstallment = self::getInstallmentCashflow($eProof);
			$eFinancialYear = self::getFinancialYearForInstallment($eProof, $eStructure['eFinancialYear'], $eCashflowInstallment);

			if($eProof->isPaymentSchedule()) {

				$isWritable = (
					($isSchedule === FALSE or $eCashflowInstallment->is($eCashflow)) and
					self::isJournalOpen($eStructure, $eProof, $eFinancialYear) and
					self::isInstallmentOpen($eProof, $eFinancialYear, FALSE) and
					self::isInstallmentFilled($eProof, $eCashflowInstallment)
				);
				$isCashflowPayer = ($isWritable and self::getInstallmentPayment($eProof, $eFinancialYear, FALSE, $eCashflowInstallment)['eCashflow']->notEmpty());

			} else {

				$isWritable = (
					($isSchedule === FALSE or $eCashflowInstallment->is($eCashflow)) and
					self::isWritable($eStructure, $eProof, $eFinancialYear)
				);
				$isCashflowPayer = ($isWritable and self::getCashflowPayment($eProof, $eFinancialYear)['eCashflow']->notEmpty());

			}

		}

		$proofWriting['fill'] = self::INVOICE_FIRST;
		$proofWriting['refusal'] = $refusal;
		$proofWriting['isWritable'] = $isWritable;
		$proofWriting['isCashflowPayer'] = $isCashflowPayer;
		$proofWriting['hasAccount'] = FALSE;
		$proofWriting['rateKept'] = NULL;
		$proofWriting['isInstallmentTaken'] = ($isSchedule and $eCashflow['installmentTaken'] !== NULL);
		$proofWriting['isInstallmentRejected'] = ($proofWriting['isInstallmentTaken'] and $eCashflow['installmentRejected']);
		$proofWriting['isYearDoubted'] = (
			// Ces annonces parlent d'une échéance ou d'autres factures du fournisseur, pas de celle qui est rattachée
			in_array($refusal, [\preaccounting\BankLib::REASON_PROOF_SCHEDULE, \preaccounting\BankLib::REASON_SETTLEMENT, \preaccounting\BankLib::REASON_THIRD_PARTY_INVOICE], TRUE) === FALSE and
			$proofWriting['cProof']->count() === 1 and
			\bank\WritingAlertLib::isYearDoubted(new \Collection([$eCashflow]), $eStructure['eFinancialYear'])
		);

		return $proofWriting;

	}

	/**
	 * Le libellé de l'écriture : le tiers, et pour un justificatif converti son montant d'origine et le
	 * cours de la BCE qui l'a converti, écrit comme elle le publie, que l'écriture garde à la place des
	 * colonnes de devise qu'elle n'a pas.
	 */
	public static function getDescription(Proof $eProof): string {

		$description = $eProof->getThirdPartyName() ?? '';

		$eExchangeRate = $eProof['eExchangeRate'];

		if($eExchangeRate->empty()) {
			return $description;
		}

		return ltrim($description.' '.number_format(abs($eProof['amountCurrency']), 2, ',', '').' '.$eExchangeRate['currency'].' à '.number_format($eExchangeRate['rate'], $eExchangeRate->getDecimals(), ',', ''));

	}

	/**
	 * Ceux qui peuvent avoir payé : l'exploitant ou les associés selon la forme juridique, comme le
	 * traitement d'une dépense sans justificatif (R-64), puis un salarié. Le 421 retiré du plan de
	 * l'exercice retire le salarié des choix, faute de compte où porter sa dette. À l'engagement, le
	 * fournisseur payé plus tard vient en tête, et c'est donc lui que la saisie coche (L3-13, L3-14).
	 */
	public static function getPayers(string $kind, \financialYear\FinancialYear $eFinancialYear): \Collection {

		$cAccount = new \Collection();

		if($eFinancialYear->isAccrualEnabled()) {

			$eAccountSupplier = \account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $eFinancialYear);

			if($eAccountSupplier->notEmpty()) {
				$cAccount[$eAccountSupplier['class']] = $eAccountSupplier;
			}

		}

		foreach(WithoutProofLib::getAccounts($kind, $eFinancialYear)->find(fn($eAccount) => $eAccount->notEmpty()) as $eAccount) {
			$cAccount[$eAccount['class']] = $eAccount;
		}

		$eAccountEmployee = \account\AccountLib::askByClass(self::EMPLOYEE_CLASS, $eFinancialYear);

		if($eAccountEmployee->notEmpty()) {
			$cAccount[$eAccountEmployee['class']] = $eAccountEmployee;
		}

		return $cAccount;

	}

	/**
	 * Le salarié n'est jamais coché d'office : il demande un tiers que rien ne permet de deviner.
	 */
	private static function getPayerDefault(\Collection $cAccountPayer): ?string {

		$eAccount = $cAccountPayer->find(fn($eAccount) => $eAccount['class'] !== self::EMPLOYEE_CLASS)->first();

		return ($eAccount === NULL) ? NULL : $eAccount['class'];

	}

	/**
	 * La contrepartie, du TTC de toutes les écritures de charge, sans TVA. Le tiers est celui du compte
	 * courant de l'associé ; celui du salarié se choisit dans la grille (L3-3). Le fournisseur est le
	 * tiers lu (R-22b), à son compte propre s'il en porte un, comme une facture à l'engagement.
	 */
	public static function getPayerOperation(array $proofWriting, ?string $payer, \Collection $cOperation, \financialYear\FinancialYear $eFinancialYear): \journal\Operation {

		$eOperationFirst = $cOperation->first();

		// Payée par l'opération, la facture s'inscrit d'abord au fournisseur, que le règlement solde ensuite
		if($payer === self::CASHFLOW) {
			$payer = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
		}

		$eAccount = ($payer === NULL or $payer === self::ASSOCIATE) ? new \account\Account() : $proofWriting['cAccountPayer'][$payer];
		// Une ligne de sens contraire se retranche : la TVA due d'une pièce autoliquidée en franchise.
		$amount = round($cOperation->sum(fn(\journal\Operation $eOperation) => ($eOperation['type'] === $eOperationFirst['type']) ? $eOperation['amountIncludingVAT'] : -$eOperation['amountIncludingVAT']), 2);

		if($payer === \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS) {
			$eThirdParty = $proofWriting['eProof']['thirdParty'];
			$accountLabel = $eThirdParty->getSupplierAccountLabel();
		} else {
			$eThirdParty = $eAccount->empty() ? new \thirdParty\ThirdParty() : $eAccount['thirdParty'];
			$accountLabel = $eAccount->empty() ? NULL : \account\AccountLabelLib::pad($eAccount['class']);
		}

		return new \journal\Operation([
			'account' => $eAccount,
			'accountNumber' => $eAccount->empty() ? NULL : $eAccount['class'],
			'accountLabel' => $accountLabel,
			'description' => $eOperationFirst['description'],
			'document' => $eOperationFirst['document'],
			'type' => match($eOperationFirst['type']) {
				\journal\Operation::DEBIT => \journal\Operation::CREDIT,
				\journal\Operation::CREDIT => \journal\Operation::DEBIT,
			},
			'amount' => $amount,
			'amountIncludingVAT' => $amount,
			'date' => $eOperationFirst['date'],
			'financialYear' => $eFinancialYear,
			'thirdParty' => $eThirdParty,
			'vatRate' => 0.0,
			'vatAmount' => 0.0,
		]);

	}

	/**
	 * Les associés choisis, par index de la ligne du payeur (`associate[<index>]`). L'autocomplétion ne
	 * poste rien tant qu'aucun tiers n'est choisi, d'où le refus sur l'absence. La lecture se fait avant
	 * la transaction de l'écriture, pour que ce refus n'ait rien à annuler.
	 *
	 * @return \thirdParty\ThirdParty[]
	 */
	public static function getAssociates(array $input): array {

		$associates = [];

		foreach(array_filter(var_filter($input['associate'] ?? [], 'array')) as $index => $thirdParty) {

			$eThirdParty = \thirdParty\ThirdPartyLib::getById(var_filter($thirdParty, '?int'));

			if($eThirdParty->empty()) {
				\account\Account::fail('thirdParty.associate', wrapper: 'associate');
				return [];
			}

			$associates[$index] = $eThirdParty;

		}

		if($associates === []) {
			\account\Account::fail('thirdParty.associate', wrapper: 'associate');
		}

		return $associates;

	}

	/**
	 * Ce que la ligne du payeur montre de l'associé choisi avant l'enregistrement : son compte courant dans
	 * l'exercice s'il en a un, et son numéro, celui que `createAssociate()` écrira ; sans compte, la classe que
	 * `AccountLib::getOrCreateAssociate()` lui créera, et aucun numéro. Sans associé, ni l'un ni l'autre.
	 *
	 * @return array{eAccount: \account\Account, nextClass: ?string, accountLabel: ?string}
	 */
	public static function getAssociateLine(\thirdParty\ThirdParty $eThirdParty, \financialYear\FinancialYear $eFinancialYear): array {

		$eAccount = $eThirdParty->empty() ? new \account\Account() : \account\AccountLib::getAssociate($eThirdParty, $eFinancialYear);

		return [
			'eAccount' => $eAccount,
			'nextClass' => ($eThirdParty->notEmpty() and $eAccount->empty()) ? \account\AccountLib::getNextAssociateClass() : NULL,
			'accountLabel' => $eAccount->empty() ? NULL : \account\AccountLabelLib::pad($eAccount['class']),
		];

	}

	/**
	 * Le compte courant de chaque associé, le sien s'il en a déjà un dans l'exercice, se crée sinon dans
	 * la transaction de l'écriture, puis la ligne du
	 * payeur le reçoit dans une copie du POST, que `prepareOperations()` construit comme une saisie
	 * ordinaire : aucune valeur hors du plan n'entre dans `accountNumber`, et le POST n'est pas réécrit.
	 *
	 * @param \thirdParty\ThirdParty[] $associates
	 */
	public static function createAssociate(array $input, array $associates): array {

		$eFinancialYear = \financialYear\FinancialYearLib::getById($input['financialYear'] ?? NULL);

		foreach($associates as $index => $eThirdParty) {

			$eAccount = \account\AccountLib::getOrCreateAssociate($eThirdParty, $eFinancialYear);

			$input['accountNumber'][$index] = $eAccount['class'];
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($eAccount['class']);
			$input['thirdParty'][$index] = $eThirdParty['id'];

		}

		return $input;

	}

	/**
	 * Un associé paie : « Un associé », dont le compte courant se crée avec l'écriture, ou le compte
	 * courant d'un associé que « Payé par » propose.
	 */
	public static function isAssociatePayer(?string $payer): bool {

		return (
			$payer === self::ASSOCIATE or
			($payer !== NULL and \account\AccountLabelLib::isFromClass($payer, \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS))
		);

	}

	/**
	 * Les choix de « Payé par » qui demandent « Payé le ».
	 *
	 * @return string[]
	 */
	private static function getAssociatePayers(array $proofWriting): array {

		$payers = array_values(array_filter($proofWriting['cAccountPayer']->getColumn('class'), fn(string $class) => self::isAssociatePayer($class)));

		if($proofWriting['withAssociate']) {
			$payers[] = self::ASSOCIATE;
		}

		return $payers;

	}

	/**
	 * À l'engagement, la facture qu'un associé paie à un fournisseur nommé reste due à celui-ci jusqu'au
	 * paiement, comme celle que l'opération bancaire règle : la facture s'écrit au 401, et le règlement solde
	 * ce 401 au compte courant de l'associé, à la date où il a payé (PCG art. 1214-40 et 1214-45, Code de
	 * commerce art. R.123-174). Sans fournisseur ou sans 401 au plan, aucun compte ne porte cette dette, et
	 * la grille écrit le compte courant de l'associé, comme en trésorerie.
	 */
	public static function isAssociateSettlement(\financialYear\FinancialYear $eFinancialYear, Proof $eProof, ?string $payer): bool {

		return (
			self::isAssociatePayer($payer) and
			$eFinancialYear->isAccrualEnabled() and
			$eProof['thirdParty']->notEmpty() and
			\account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS, $eFinancialYear)->notEmpty()
		);

	}

	/**
	 * Le compte que la ligne du payeur écrit : celui du payeur, sauf pour l'associé qui règle à l'engagement
	 * la facture d'un fournisseur, dont la facture s'écrit au 401 (isAssociateSettlement()).
	 */
	public static function getPayerColumn(array $proofWriting, ?string $payer, \financialYear\FinancialYear $eFinancialYear): ?string {

		if(self::isAssociateSettlement($eFinancialYear, $proofWriting['eProof'], $payer)) {
			return \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
		}

		return $payer;

	}

	/**
	 * En trésorerie, la charge que paie un associé s'écrit à la date où il a payé (CGI art. 74, a), que
	 * checkAssociatePayer() exige de chaque ligne, dans l'exercice de cette date : la copie de l'entrée le
	 * reçoit, comme `createAssociate()` y pose le compte. À l'engagement, la grille garde l'exercice de la
	 * pièce, et le règlement prend celui du paiement (createAssociateSettlement()).
	 */
	public static function applyPaidAt(array $input, array $checked): array {

		if($checked['paidAt'] === NULL or $checked['eFinancialYear']->isAccrualEnabled()) {
			return $input;
		}

		$input['financialYear'] = $checked['eFinancialYearPaid']['id'];

		return $input;

	}

	/**
	 * Le compte courant que le règlement crédite, dans l'exercice de « Payé le » : celui de l'associé choisi,
	 * créé s'il n'en a pas, ou celui que « Payé par » proposait, retrouvé par son associé quand l'exercice du
	 * paiement n'est pas celui de la pièce.
	 *
	 * @param \thirdParty\ThirdParty[] $associates
	 */
	public static function getAssociateAccount(?string $paidBy, array $associates, array $checked): \account\Account {

		$eFinancialYearPaid = $checked['eFinancialYearPaid'];

		if($paidBy === self::ASSOCIATE) {
			return \account\AccountLib::getOrCreateAssociate(first($associates), $eFinancialYearPaid);
		}

		$eAccount = \account\AccountLib::askByClass($paidBy, $checked['eFinancialYear']);

		if($eAccount->notEmpty() and $eAccount['thirdParty']->notEmpty()) {
			return \account\AccountLib::getOrCreateAssociate($eAccount['thirdParty'], $eFinancialYearPaid);
		}

		return \account\AccountLib::askByClass($paidBy, $eFinancialYearPaid);

	}

	/**
	 * Le paiement par l'associé de la facture que la saisie vient d'écrire au 401, au journal des opérations
	 * diverses et à la date de « Payé le » : le 401 du fournisseur, avec le compte, le tiers et la pièce de la
	 * ligne de la facture et dans le sens contraire, contre le compte courant de l'associé, puis le lettrage
	 * des deux groupes. Une facture d'un autre exercice se lettre à l'ouverture de celui du paiement
	 * (`LetteringLib::letterOpening()`), et seulement si la pièce porte un numéro. La TVA qui attendait le
	 * paiement (moveVatToPending()) devient déductible à cette date : chaque ligne passe du 44589 au 44566
	 * dans le même groupe, sans écriture liée, avec le taux de sa charge, ce que lit
	 * `\vat\VatLib::getPendingFlipOperations()`. Un avoir rectifie une facture dont la TVA est déduite : il
	 * réduit la déduction le mois où il est connu (CGI art. 271, II, 3), à sa date, quel que soit le jour du
	 * remboursement, et sa TVA n'attend donc pas.
	 */
	public static function createAssociateSettlement(\structure\Structure $eStructure, \Collection $cOperation, Proof $eProof, \account\Account $eAccountAssociate, array $checked): \Collection {

		$eOperationInvoice = self::getSupplierOperation($cOperation, $eProof);

		$credit = (self::getType(self::convert($eProof)) === \journal\Operation::CREDIT);

		if($eAccountAssociate->empty()) {
			\journal\Operation::fail('paidAt.associateAccount', [$credit]);
			return new \Collection();
		}

		if($eOperationInvoice->empty()) {
			\journal\Operation::fail('paidAt.supplier', [$credit]);
			return new \Collection();
		}

		$cOperationVat = $credit ? new \Collection() : self::moveVatToPending($eOperationInvoice['hash'], $checked['eFinancialYear'], $checked['paidAt']);

		$lines = [
			[
				'accountNumber' => $eOperationInvoice['accountNumber'],
				'accountLabel' => $eOperationInvoice['accountLabel'],
				'thirdParty' => $eOperationInvoice['thirdParty']['id'],
				'type' => self::getOppositeType($eOperationInvoice['type']),
				'amount' => $eOperationInvoice['amount'],
				'vatRate' => 0,
				'vatRule' => NULL,
			],
			[
				'accountNumber' => $eAccountAssociate['class'],
				'accountLabel' => \account\AccountLabelLib::pad($eAccountAssociate['class']),
				'thirdParty' => $eAccountAssociate['thirdParty']->empty() ? '' : $eAccountAssociate['thirdParty']['id'],
				'type' => $eOperationInvoice['type'],
				'amount' => $eOperationInvoice['amount'],
				'vatRate' => 0,
				'vatRule' => NULL,
			],
		];

		foreach($cOperationVat as $eOperationVat) {

			$lines[] = [
				'accountNumber' => \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT,
				'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT),
				'thirdParty' => '',
				'type' => $eOperationVat['type'],
				'amount' => $eOperationVat['amount'],
				'vatRate' => $eOperationVat['operation']['vatRate'],
				'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE,
			];

			$lines[] = [
				'accountNumber' => \account\AccountSetting::VAT_BUY_PENDING_CLASS,
				'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::VAT_BUY_PENDING_CLASS),
				'thirdParty' => '',
				'type' => self::getOppositeType($eOperationVat['type']),
				'amount' => $eOperationVat['amount'],
				'vatRate' => 0,
				'vatRule' => NULL,
			];

		}

		$input = [
			'financialYear' => $checked['eFinancialYearPaid']['id'],
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
			'date' => array_fill(0, count($lines), $checked['paidAt']),
			'description' => array_fill(0, count($lines), $eOperationInvoice['description']),
			'document' => array_fill(0, count($lines), $eOperationInvoice['document']),
			'vatValue' => array_fill(0, count($lines), 0),
		];

		foreach(['accountNumber', 'accountLabel', 'thirdParty', 'type', 'amount', 'vatRate', 'vatRule'] as $property) {
			$input[$property] = array_column($lines, $property);
		}

		$cOperationSettlement = \journal\OperationLib::prepareOperations($eStructure, $input);

		if($cOperationSettlement->notEmpty()) {
			\journal\LetteringLib::letterSettled($checked['eFinancialYearPaid'], [$eOperationInvoice['hash'], $cOperationSettlement->first()['hash']]);
		}

		return $cOperationSettlement;

	}

	/**
	 * La taxe d'une prestation de services est exigible chez le fournisseur quand il encaisse le prix, sauf
	 * s'il a opté pour les débits (CGI art. 269, 2, c, maintenu en 2027 ; voir aussi CIBS, art. L214-6), et le
	 * droit à déduction naît à ce moment (CGI art. 271, I, 2 ; repris au 1er janvier 2027 par
	 * CIBS, art. L222-2). La saisie ne connaît pas cette option et retient l'encaissement : payée par l'associé
	 * un autre jour que la facture, la TVA attend au 44589 dans le groupe de la facture, et la ligne de charge
	 * le désigne comme son compte de TVA. Avec l'option, la déduction vient plus tard que le droit, jamais plus
	 * tôt. Celle d'un bien se déduit à la facture. Un plan sans 44589 (association) laisse la TVA au 44566,
	 * comme les autres saisies depuis un justificatif. Rend les lignes de TVA passées au 44589, avec le taux
	 * de leur charge.
	 *
	 * Sans `$paidAt`, la facture est une pièce modifiée dont la TVA attendait déjà (`OperationLib::prepareOperations()`) :
	 * elle attend toujours, quel que soit le jour du paiement.
	 */
	public static function moveVatToPending(string $hash, \financialYear\FinancialYear $eFinancialYear, ?string $paidAt = NULL): \Collection {

		$cOperationVat = \journal\Operation::model()
			->select([
				'id', 'date', 'type', 'amount', 'accountNumber', 'accountLabel',
				'operation' => ['accountLabel', 'vatRate', 'vatAccountNumber'],
			])
			->whereHash($hash)
			->whereAccountNumber(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT)
			->whereOperation('!=', NULL)
			->getCollection();

		$eOperationFirst = $cOperationVat->first();

		if(
			$eOperationFirst === NULL or
			$eOperationFirst['date'] === $paidAt or
			\account\AccountLib::askByClass(\account\AccountSetting::VAT_BUY_PENDING_CLASS, $eFinancialYear)->empty()
		) {
			return new \Collection();
		}

		$plan = \vat\VatLib::getAccountingPlan($eFinancialYear);

		$cOperationVatPending = $cOperationVat->find(fn(\journal\Operation $eOperationVat) => \preaccounting\FecLib::isVatPendingOnAccount(\account\AccountSetting::VAT_BUY_PENDING_CLASS, $plan, $eOperationVat['operation']['accountLabel']));

		foreach($cOperationVatPending as $eOperationVat) {

			$eOperationVat['accountNumber'] = \account\AccountSetting::VAT_BUY_PENDING_CLASS;
			$eOperationVat['accountLabel'] = \account\AccountLabelLib::pad(\account\AccountSetting::VAT_BUY_PENDING_CLASS);
			\journal\OperationLib::update($eOperationVat, ['accountNumber', 'accountLabel']);

			$eOperationVat['operation']['vatAccountNumber'] = \account\AccountSetting::VAT_BUY_PENDING_CLASS;
			\journal\OperationLib::update($eOperationVat['operation'], ['vatAccountNumber']);

		}

		return $cOperationVatPending;

	}

	/**
	 * La TVA de ces lignes, qui attendait au compte `$waitingClass` avant que la pièce ne soit modifiée, y revient : le recalcul
	 * de `OperationLib::prepareOperations()` l'a mise à `$vatClass` ou à l'un de ses sous-comptes, avant le règlement ou la
	 * facture. Une TVA autoliquidée est due et déduite dans la même pièce : elle n'attend rien.
	 */
	public static function moveVatToWaiting(string $hash, string $vatClass, string $waitingClass, \Collection $cOperationOrigin): void {

		$cOperationVat = \journal\Operation::model()
			->select(['id', 'operation' => ['id']])
			->whereHash($hash)
			->whereAccountLabel('LIKE', $vatClass.'%')
			->whereAccountLabel('NOT LIKE', \account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS.'%')
			->whereOperation('IN', $cOperationOrigin)
			->getCollection();

		foreach($cOperationVat as $eOperationVat) {

			$eOperationVat['accountNumber'] = $waitingClass;
			$eOperationVat['accountLabel'] = \account\AccountLabelLib::pad($waitingClass);
			\journal\OperationLib::update($eOperationVat, ['accountNumber', 'accountLabel']);

			$eOperationVat['operation']['vatAccountNumber'] = $waitingClass;
			\journal\OperationLib::update($eOperationVat['operation'], ['vatAccountNumber']);

		}

	}

	private static function getOppositeType(string $type): string {

		return match($type) {
			\journal\Operation::DEBIT => \journal\Operation::CREDIT,
			\journal\Operation::CREDIT => \journal\Operation::DEBIT,
		};

	}

	/**
	 * La ligne de la facture qu'une saisie vient d'écrire au fournisseur du justificatif, que son
	 * règlement solde : checkJournal() en a exigé une, dans le sens de la dette.
	 */
	public static function getSupplierOperation(\Collection $cOperation, Proof $eProof): \journal\Operation {

		$typeSupplier = self::getSupplierType(self::convert($eProof));

		return $cOperation->find(fn(\journal\Operation $eOperation) => (
			\account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES) and
			$eOperation['thirdParty']->is($eProof['thirdParty']) and
			$eOperation['type'] === $typeSupplier
		))->first() ?? new \journal\Operation();

	}

	/**
	 * Une écriture au 421 sans tiers ne dit pas envers qui la structure est en dette (L3-3). Seule la
	 * saisie ouverte depuis un justificatif l'exige : la règle du livre journal ne change pas.
	 */
	public static function hasEmployeeWithoutThirdParty(\Collection $cOperation): bool {
		return self::hasClassWithoutThirdParty($cOperation, self::EMPLOYEE_CLASS);
	}

	/**
	 * Une dette fournisseur sans tiers ne se lettre pas depuis la vue du tiers (L3-17) : son paiement ne
	 * serait jamais justifié par lettrage. Même règle que le 421, et pour la même saisie (L3-25).
	 */
	public static function hasSupplierWithoutThirdParty(\Collection $cOperation): bool {
		return self::hasClassWithoutThirdParty($cOperation, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS);
	}

	private static function hasClassWithoutThirdParty(\Collection $cOperation, string $class): bool {

		return $cOperation->find(fn($eOperation) => (
			str_starts_with($eOperation['accountLabel'], $class) and
			$eOperation['thirdParty']->empty()
		))->notEmpty();

	}

	/**
	 * Un avoir payé de sa poche se rembourse : l'écriture de charge passe au crédit.
	 */
	public static function getType(Proof $eProof): string {
		return ($eProof['amount'] > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
	}

	// Le sens de la ligne fournisseur, contraire à celui de la charge : au crédit pour une facture, au débit pour un avoir
	private static function getSupplierType(Proof $eProof): string {
		return self::getOppositeType(self::getType($eProof));
	}

	/**
	 * Pose sur un brouillon de caisse le compte et le taux repris, sans rien écrire : le formulaire de
	 * la ligne les montre comme si la personne les avait saisis, et le TTC saisi reste (L3-2). HT et
	 * TVA suivent le taux, comme le calcul du formulaire.
	 */
	public static function fillCash(\cash\Cash $eCash, array $proofWriting): void {

		$eCash->expects(['date', 'amountIncludingVat', 'vatRequired', 'accountNumber']);

		if($proofWriting['used'] === FALSE) {
			return;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getByDate($eCash['date']);

		$accountLabel = self::getAccountLabel($proofWriting['eProof'], $proofWriting['fill'], $eFinancialYear);

		if($accountLabel !== NULL) {

			$eAccount = \account\AccountLib::getLongestPrefix($accountLabel, $eFinancialYear);

			// Le champ du compte est un autocomplete, qui affiche l'élément et non le numéro
			if($eAccount->notEmpty()) {
				$eCash['accountNumber'] = $eAccount['class'];
				$eCash['eAccount'] = $eAccount;
				$eCash['vatRequired'] = $eCash->requireVat();
			}

		}

		if($proofWriting['rateKept'] !== NULL and $eCash['vatRequired']) {

			$eCash['vatRate'] = $proofWriting['rateKept'];
			$eCash['vat'] = round($eCash['amountIncludingVat'] - $eCash['amountIncludingVat'] / (1 + $proofWriting['rateKept'] / 100), 2);
			$eCash['amountExcludingVat'] = round($eCash['amountIncludingVat'] - $eCash['vat'], 2);

		}

	}

	/**
	 * Une ligne de caisse garde son TTC saisi : le taux lu s'y reprend dès qu'il est seul, quelle que
	 * soit l'issue (L3-2). Une TVA qui égale ou dépasse le TTC se dit telle quand aucune base n'est lue ;
	 * une base lue reste citée, c'est celle du papier. Une relance ne se reprend pas : son total mêle la
	 * facture qu'elle réclame et ses frais, et l'achat reste celui de la facture d'origine
	 * (`Proof::isReminder()`). Rattachée au même paiement, cette facture est alors seule à être regardée. Un
	 * bulletin de paie ne se reprend pas non plus : le débit qu'il justifie est le net payé, et la charge qu'il
	 * porte est le brut, que la saisie du débit compenserait avec les retenues (`Proof::isPayslip()`).
	 * `$accounts` porte les comptes habituels des tiers déjà lus pour toute une page (`getAccountLabel()`).
	 */
	private static function prepare(\Collection $cProof, float $amount, string $type, bool $used, bool $isCash, \financialYear\FinancialYear $eFinancialYear, ?array $accounts = NULL): ?array {

		$cProof = $cProof->find(fn(Proof $eProof) => ($eProof->isReminder() === FALSE and $eProof->isPayslip() === FALSE));

		$cProofConverted = new \Collection();

		foreach($cProof as $key => $eProof) {
			$cProofConverted[$key] = self::convert($eProof);
		}

		$cProof = $cProofConverted;

		if($cProof->count() > 1 and $isCash === FALSE) {
			return self::prepareSeveral($cProof, $amount, $type, $used, $eFinancialYear);
		}

		if($cProof->count() !== 1) {
			return NULL;
		}

		$eProof = $cProof->first();

		$fill = self::getFill($eProof, $amount, $type);

		if($fill === NULL) {
			return NULL;
		}

		if($eProof['written']) {
			$fill = self::WRITTEN;
		}

		$rates = self::getRates($eProof);
		$hasReadBase = (array_filter(array_column($eProof['vatByRate'] ?? [], 'base'), fn($base) => $base !== NULL) !== []);

		// Une ligne de caisse reprend le seul taux lu (L3-2), et le 0 % d'un échéancier, qui n'en porte aucun, comme
		// la grille des écritures (`getRateKeptDefault()`)
		if($isCash and $fill !== self::WRITTEN) {
			$rateKept = (count($rates) === 1) ? $rates[0]['rate'] : self::getRateKeptDefault($eProof, $fill);
		} else {
			$rateKept = self::getRateKept($eProof, $fill);
		}

		return [
			'eProof' => $eProof,
			'cProof' => $cProof,
			'fill' => $fill,
			'used' => $used,
			'rates' => count($rates),
			'rateKept' => $rateKept,
			'hasAccount' => (self::getAccountLabel($eProof, $fill, $eFinancialYear, $accounts) !== NULL),
			'readBase' => round(array_sum(array_column($rates, 'base')), 2),
			'readVat' => round(array_sum(array_column($rates, 'amount')), 2),
			'vatOverAmount' => ($hasReadBase === FALSE and self::isVatOverAmount($eProof, $rates)),
		];

	}

	/**
	 * Plusieurs justificatifs se reprennent ensemble quand chacun se reprend en entier et qu'aucun n'est
	 * déjà écrit, et que leurs TTC font le montant de l'opération : une écriture par taux et par
	 * justificatif, chacune avec son tiers et sa pièce (G3-6). Sinon, rien n'est repris.
	 */
	private static function prepareSeveral(\Collection $cProof, float $amount, string $type, bool $used, \financialYear\FinancialYear $eFinancialYear): ?array {

		$total = 0.0;

		foreach($cProof as $eProof) {

			if(
				$eProof['written'] or
				$eProof['amount'] === NULL or
				self::getFill($eProof, abs($eProof['amount']), $type) !== self::FULL
			) {
				return NULL;
			}

			$total += abs($eProof['amount']);

		}

		if(round($total, 2) !== round($amount, 2)) {
			return NULL;
		}

		$hasAccount = FALSE;

		foreach($cProof as $eProof) {
			$hasAccount = ($hasAccount or self::getAccountLabel($eProof, self::FULL, $eFinancialYear) !== NULL);
		}

		return [
			'eProof' => $cProof->first(),
			'cProof' => $cProof,
			'fill' => self::FULL,
			'used' => $used,
			'rates' => 0,
			'rateKept' => NULL,
			'hasAccount' => $hasAccount,
			'readBase' => 0.0,
			'readVat' => 0.0,
			'vatOverAmount' => FALSE,
		];

	}

	/**
	 * Les écritures de charge que reprend l'attribution, justificatif après justificatif. Un seul prend
	 * le TTC de l'opération, que son montant diffère ou non ; plusieurs ne se reprennent que s'ils le
	 * font ensemble, chacun pour son TTC.
	 */
	public static function getOperationsWriting(array $proofWriting, float $amount, string $type, string $description, ?string $date, \financialYear\FinancialYear $eFinancialYear): \Collection {

		$cProof = $proofWriting['cProof'];

		$cOperation = new \Collection();

		if($proofWriting['fill'] === self::INVOICE_FIRST) {
			return $cOperation;
		}

		foreach($cProof as $eProof) {

			$amountProof = ($cProof->count() === 1) ? $amount : abs($eProof['amount']);

			// Le libellé est celui du justificatif, comme à sa saisie depuis le journal (`prepareJournal()`) : le tiers dit
			// mieux la charge au grand livre que le libellé de la banque, qui ne reste que pour un justificatif sans tiers
			$descriptionProof = self::getDescription($eProof);

			foreach(self::getOperations($eProof, $proofWriting['fill'], $amountProof, $type, ($descriptionProof !== '') ? $descriptionProof : $description, $date, $eFinancialYear) as $eOperation) {
				$cOperation[] = $eOperation;
			}

		}

		return $cOperation;

	}

	/**
	 * Une TVA qui atteint le TTC ne laisse aucune base : l'écart se signale même quand une base nulle
	 * boucle la somme, sans quoi la saisie partirait à 0 € HT.
	 */
	private static function isVatOverAmount(Proof $eProof, array $rates): bool {
		return ($eProof['amount'] !== NULL and round(array_sum(array_column($rates, 'amount')), 2) >= round(abs($eProof['amount']), 2));
	}

	/** @param list<string> $hashesExcluded Les groupes d'écritures que `written` ne compte pas */
	private static function getProofSelection(array $hashesExcluded = []): array {

		return ProofElement::getSelection() + [
			'thirdParty' => \thirdParty\ThirdParty::getSelection(),
			'written' => new \Sql(new OperationModel()->whereProof(new \Sql('m1.id'))->whereHash('NOT IN', $hashesExcluded, if: $hashesExcluded !== [])->existsSql(), 'bool'),
		];

	}

	/**
	 * Le justificatif en devise, converti en euros au taux de référence de la BCE de sa date, que
	 * l'écriture reprend : la dette en devise se convertit au « dernier cours du change » (PCG,
	 * art. 420-5), et la TVA au dernier taux publié par la BCE au jour de l'exigibilité
	 * (BOI-TVA-DECLA-30-20-20-10 § 390), qui pour un achat est la date de la facture. Le montant
	 * d'origine reste sur le justificatif : seule la copie rendue est convertie.
	 *
	 * TTC, bases et TVA se divisent par le taux, au centime. Quand la ventilation lue fait le TTC,
	 * l'écart d'arrondi va sur la plus grosse base, comme `computeBases()`, pour que la copie le fasse
	 * encore ; quand elle ne le fait pas, l'écart reste, et `getFill()` le signale comme en euros.
	 *
	 * Un justificatif en euros ou sans devise se rend tel quel. En devise, sans date ou sans taux publié
	 * dans les `EXCHANGE_RATE_DELAY` jours, aussi : `getFill()` n'en propose alors rien. `$exchangeRates`
	 * porte les taux qu'une liste a lus pour toute sa page (`ExchangeRateLib::getByDates()`), par devise puis
	 * par date : le taux s'y prend, et ne se lit en base que pour une date qu'ils n'ont pas.
	 */
	public static function convert(Proof $eProof, array $exchangeRates = []): Proof {

		$eProof->expects(['currency', 'date', 'amount', 'vatByRate']);

		// L'écran et le libellé lisent le cours, vide hors conversion. Une copie déjà convertie garde le
		// sien : `prepareJournal()` convertit, puis `prepare()` rejoue la conversion sur sa copie.
		$eProof['eExchangeRate'] ??= new \company\ExchangeRate();

		if($eProof['currency'] === NULL or $eProof['currency'] === self::CURRENCY or $eProof['date'] === NULL) {
			return $eProof;
		}

		$eExchangeRate = $exchangeRates[$eProof['currency']][$eProof['date']] ?? \company\ExchangeRateLib::getByDate($eProof['currency'], $eProof['date']);

		if($eExchangeRate->empty()) {
			return $eProof;
		}

		$rate = $eExchangeRate['rate'];

		$amount = ($eProof['amount'] === NULL) ? NULL : round($eProof['amount'] / $rate, 2);
		$vatByRate = NULL;

		if($eProof['vatByRate'] !== NULL) {

			$vatByRate = array_map(fn(array $vat) => [
				'rate' => $vat['rate'],
				'base' => ($vat['base'] === NULL) ? NULL : round((float)$vat['base'] / $rate, 2),
				'amount' => round((float)$vat['amount'] / $rate, 2),
			], $eProof['vatByRate']);

			$bases = array_column($eProof['vatByRate'], 'base');

			if(
				$amount !== NULL and
				$vatByRate !== [] and
				in_array(NULL, $bases, TRUE) === FALSE and
				round(array_sum(array_map(fn(array $vat) => (float)$vat['base'] + (float)$vat['amount'], $eProof['vatByRate'])), 2) === round($eProof['amount'], 2)
			) {

				$largest = array_key_first($vatByRate);

				foreach($vatByRate as $key => $vat) {
					if(abs($vat['base']) > abs($vatByRate[$largest]['base'])) {
						$largest = $key;
					}
				}

				$gap = round($amount - array_sum(array_map(fn(array $vat) => $vat['base'] + $vat['amount'], $vatByRate)), 2);
				$vatByRate[$largest]['base'] = round($vatByRate[$largest]['base'] + $gap, 2);

			}

		}

		$eProofConverted = clone $eProof;
		$eProofConverted['currency'] = self::CURRENCY;
		$eProofConverted['amount'] = $amount;
		$eProofConverted['vatByRate'] = $vatByRate;
		$eProofConverted['amountCurrency'] = $eProof['amount'];
		$eProofConverted['eExchangeRate'] = $eExchangeRate;

		return $eProofConverted;

	}

	/**
	 * L'issue de la reprise, ou NULL quand le justificatif ne propose rien : ni lu ni complété à la
	 * main, sans TTC, en devise faute de taux pour le convertir (`convert()`), ou d'un sens contraire à
	 * l'opération (un avoir ne remplit pas une dépense).
	 *
	 * `$type` est un sens d'écriture, `\journal\Operation::DEBIT` ou `CREDIT`.
	 */
	public static function getFill(Proof $eProof, float $amount, string $type): ?string {

		$eProof->expects(['amount', 'vatByRate', 'currency']);

		if(
			$eProof->hasValues() === FALSE or
			$eProof['amount'] === NULL or
			round($eProof['amount'], 2) === 0.0 or
			($eProof['currency'] !== NULL and $eProof['currency'] !== self::CURRENCY)
		) {
			return NULL;
		}

		if($type !== self::getType($eProof)) {
			return NULL;
		}

		if(round(abs($eProof['amount']), 2) !== round($amount, 2)) {
			return self::AMOUNT_MISMATCH;
		}

		$rates = self::getRates($eProof);

		if($rates !== [] and (
			self::isVatOverAmount($eProof, $rates) or
			round(array_sum(array_map(fn($rate) => $rate['base'] + $rate['amount'], $rates)), 2) !== round(abs($eProof['amount']), 2)
		)) {
			return self::VAT_MISMATCH;
		}

		return self::FULL;

	}

	/**
	 * Le taux se reprend sans montant quand un seul a été lu : le formulaire calcule alors HT et TVA
	 * depuis le TTC de l'opération (L3-4). Avec plusieurs taux, aucun ne l'emporte.
	 */
	public static function getRateKept(Proof $eProof, string $fill): ?float {

		$rates = self::getRates($eProof);

		if($fill === self::FULL or $fill === self::WRITTEN or count($rates) !== 1) {
			return NULL;
		}

		return $rates[0]['rate'];

	}

	/**
	 * Le taux que les écritures proposées gardent quand le compte change. Un échéancier ne porte aucun taux
	 * (`getRates()`), et le taux par défaut du compte de charge n'en est pas un de la pièce : aucune TVA ne se
	 * déduit sur la foi du seul échéancier (CGI, art. 271, II, 1, a et 2, a ; le premier est repris au
	 * 1er janvier 2027 par CIBS, art. L224-3 ; le second reste au CGI, à côté de CIBS, art. L224-2). Son 0 % se
	 * garde donc comme un taux lu, et seule une saisie le change.
	 */
	private static function getRateKeptDefault(Proof $eProof, string $fill): ?float {

		if($eProof->isPaymentSchedule()) {
			return 0.0;
		}

		return self::getRateKept($eProof, $fill);

	}

	/**
	 * Les écritures de charge proposées, marquées comme celles d'une trame pour que la grille les
	 * reprenne telles quelles. `$amount` est le TTC de l'opération, positif.
	 */
	public static function getOperations(Proof $eProof, string $fill, float $amount, string $type, string $description, ?string $date, \financialYear\FinancialYear $eFinancialYear, ?string $accountLabelPattern = NULL): \Collection {

		$hasVat = \structure\ConfigurationLib::getConfigurationForDate(\structure\Structure::getConnected(), 'hasVat', $date ?? $eFinancialYear['endDate']);

		return self::getOperationsByHasVat($eProof, $fill, $amount, $type, $description, $date, $eFinancialYear, $hasVat, $accountLabelPattern);

	}

	/**
	 * `getOperations()` sous l'assujettissement à `$date` déjà lu, tel que l'historique de configuration le donne :
	 * NULL quand il est inconnu à cette date, ce que la règle de TVA d'un compte distingue d'une structure non
	 * redevable (`\account\AccountLib::getVatRule()`). Une page qui prépare plusieurs propositions lit
	 * l'historique une fois (`getAtOnce()`).
	 */
	private static function getOperationsByHasVat(Proof $eProof, string $fill, float $amount, string $type, string $description, ?string $date, \financialYear\FinancialYear $eFinancialYear, ?bool $hasVat, ?string $accountLabelPattern): \Collection {

		$eProof->expects(['number', 'thirdParty']);

		$accountLabel = $accountLabelPattern ?? self::getAccountLabel($eProof, $fill, $eFinancialYear);

		if($eProof->isAutoLiquidated() and $fill !== self::WRITTEN) {
			return self::getOperationsAutoLiquidation($eProof, $accountLabel, $hasVat, $amount, $type, $description, $date, $eFinancialYear);
		}

		$cOperation = new \Collection();

		if($fill === self::FULL and $hasVat === TRUE and self::getRates($eProof) !== []) {

			foreach(self::getRates($eProof) as $rate) {
				$cOperation[] = self::getOperation($eProof, $accountLabel, $type, $rate['base'], $rate['amount'], $rate['rate'], $description, $date, $eFinancialYear, $hasVat);
			}

			return $cOperation;

		}

		$rateKept = ($hasVat === TRUE) ? self::getRateKeptDefault($eProof, $fill) : NULL;

		if($rateKept === NULL) {
			$cOperation[] = self::getOperation($eProof, $accountLabel, $type, $amount, NULL, NULL, $description, $date, $eFinancialYear, $hasVat);
		} else {
			$vat = round($amount - $amount / (1 + $rateKept / 100), 2);
			$cOperation[] = self::getOperation($eProof, $accountLabel, $type, round($amount - $vat, 2), $vat, $rateKept, $description, $date, $eFinancialYear, $hasVat);
		}

		return $cOperation;

	}

	/**
	 * La TVA due d'une pièce autoliquidée telle que la fiche l'annonce, une entrée par taux. C'est toujours celle de la
	 * pièce entière : une fois le bien livré ou le service rendu, la taxe que l'acheteur doit ne suit pas ses paiements,
	 * alors qu'un acompte versé avant un service rend la sienne exigible (CGI, art. 269, 2, b bis et d ; repris au 1er
	 * janvier 2027 par CIBS, art. L214-7, et CIBS, art. L214-3).
	 *
	 * Écrite à son montant, la pièce a la TVA due de ses écritures, sans recalcul, la grille ayant pu en corriger le taux.
	 * Écrite en partie, elle a le taux de ses écritures quand elles n'en ont qu'un, à vérifier, le reste pouvant en avoir
	 * un autre. Sinon le taux normal, à vérifier aussi, la loi fixant le taux d'après le bien ou le service. Un total qui
	 * dépasse la pièce compte aussi autre chose, un total nul vient d'un virement rejeté ou d'une écriture annulée, et un
	 * total de sens contraire n'est pas celui de la pièce : aucun ne dit son taux.
	 *
	 * Une pièce en devise se compare en euros, au cours de sa date (`convert()`). Payée à un autre cours, elle paraît écrite
	 * en partie ou dépassée.
	 *
	 * Vide pour une pièce qui n'est pas autoliquidée ou n'a pas de montant, et dans une zone sans taux normal tant que la
	 * pièce n'est pas écrite à son montant.
	 *
	 * @return list<array{rate: ?float, amount: float, currency: string, isRateToCheck: bool}>
	 */
	public static function getAutoLiquidationDue(Proof $eProof): array {

		$eProof->expects(['amount', 'isVatRequired']);

		if($eProof->isAutoLiquidated() === FALSE or $eProof['amount'] === NULL) {
			return [];
		}

		$cOperation = self::getAutoLiquidationOperations($eProof);
		$total = round($cOperation->sum(fn(\journal\Operation $eOperation) => $eOperation->getSignedAmount()), 2);

		$eProofConverted = self::convert($eProof);

		// Sans cours publié à cette date, la comparaison n'est pas possible
		$amount = ($eProofConverted->getCurrency() === self::CURRENCY) ? $eProofConverted['amount'] : 0.0;
		$due = [];

		if($total * $amount > 0.0 and abs($total) <= abs($amount)) {
			$lines = self::getAutoLiquidationWritten($cOperation);
			$due = self::sumAutoLiquidationDue(($lines === []) ? self::getAutoLiquidationByAccount($eProof, $cOperation) : $lines);
		}

		if($due !== [] and $total === $amount) {
			return $due;
		}

		$rate = (count($due) === 1) ? $due[0]['rate'] : NULL;
		$rate ??= (float)self::getStandardRate(\structure\Structure::getConnected());
		$vat = round($eProof['amount'] * $rate / 100, 2);

		return ($vat === 0.0) ? [] : [['rate' => $rate, 'amount' => $vat, 'currency' => $eProof->getCurrency(), 'isRateToCheck' => TRUE]];

	}

	/**
	 * Les lignes écrites pour une pièce autoliquidée : charges, immobilisations, TVA due et TVA déductible, qui font
	 * ensemble le HT, que la structure soit redevable ou en franchise. Un paiement règle parfois plusieurs pièces : une
	 * ligne qui en nomme une autre, à la casse et à la ponctuation près, est écartée.
	 */
	private static function getAutoLiquidationOperations(Proof $eProof): \Collection {

		$hashes = self::withoutClosingGroups(self::getHashesByProof($eProof));

		if($hashes === []) {
			return new \Collection();
		}

		$classes = [(string)\account\AccountSetting::CHARGE_ACCOUNT_CLASS, (string)\account\AccountSetting::ASSET_GENERAL_CLASS, \account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, \account\AccountSetting::VAT_BUY_CLASS_PREFIX];
		$numberKeys = [NULL, ProofLib::getNumberKey($eProof['number'])];

		return \journal\Operation::model()
			->select(['id', 'hash', 'operation', 'accountLabel', 'type', 'amount', 'document', 'financialYear' => ['accountingMode']])
			->whereHash('IN', $hashes)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->find(fn(\journal\Operation $eOperation) => (in_array(ProofLib::getNumberKey($eOperation['document']), $numberKeys, TRUE) and \account\AccountLabelLib::isFromClasses($eOperation['accountLabel'], $classes)));

	}

	/**
	 * La TVA due que les écritures portent au 4452, sans la recalculer, donc en euros. Son taux est celui de la zone qui
	 * donne ce montant au centime près, `NULL` quand aucun ne le donne : une TVA saisie à la main, ou plusieurs taux sur
	 * une seule ligne. La base est la charge dont la ligne est tirée, ou le HT de tout le groupe quand elle n'est liée à
	 * aucune, en franchise ou reprise d'un FEC.
	 */
	private static function getAutoLiquidationWritten(\Collection $cOperation): array {

		$cOperationDue = $cOperation->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS));
		$written = [];

		foreach($cOperationDue as $eOperationDue) {

			$eOperationLinked = $eOperationDue['operation'];
			$key = $eOperationLinked->empty() ? $eOperationDue['hash'] : 'operation-'.$eOperationLinked['id'];

			$written[$key] ??= [
				'amount' => 0.0,
				'base' => round($cOperation
					->find(fn(\journal\Operation $eOperation) => $eOperationLinked->empty() ? ($eOperation['hash'] === $eOperationDue['hash']) : $eOperation->is($eOperationLinked))
					->sum(fn(\journal\Operation $eOperation) => $eOperation->getSignedAmount()), 2),
			];

			$written[$key]['amount'] -= $eOperationDue->getSignedAmount();

		}

		$vatRates = array_filter(\product\ProductSetting::getVatRates(\structure\Structure::getConnected()));
		$due = [];

		foreach($written as ['amount' => $amount, 'base' => $base]) {
			$rate = array_find($vatRates, fn(int|float $vatRate) => round($base * $vatRate / 100, 2) === round($amount, 2));
			$due[] = ['rate' => ($rate === NULL) ? NULL : (float)$rate, 'amount' => $amount, 'currency' => self::CURRENCY, 'isRateToCheck' => FALSE];
		}

		return $due;

	}

	/**
	 * La TVA due au taux du compte de chaque ligne, pour le seul livre des recettes en franchise : une comptabilité complète
	 * ou une structure redevable aurait écrit sa TVA due au 4452. Un compte sans taux prend le taux normal, à vérifier,
	 * comme un taux que la zone de la structure n'a pas : le plan n'a que ceux de la métropole, et 20 % n'existe pas à La
	 * Réunion.
	 */
	private static function getAutoLiquidationByAccount(Proof $eProof, \Collection $cOperation): array {

		if($eProof['isVatRequired'] or $cOperation->contains(fn(\journal\Operation $eOperation) => $eOperation['financialYear']->isCashReceipts() === FALSE)) {
			return [];
		}

		$eStructure = \structure\Structure::getConnected();
		$rateStandard = (float)self::getStandardRate($eStructure);
		$vatRates = array_filter(\product\ProductSetting::getVatRates($eStructure));

		return $cOperation->makeArray(function(\journal\Operation $eOperation) use($rateStandard, $vatRates): array {

			$rateAccount = self::getAutoLiquidationRate($eOperation['accountLabel'], $eOperation['financialYear']);
			$isRateToCheck = (in_array($rateAccount, $vatRates) === FALSE);
			$rate = $isRateToCheck ? $rateStandard : $rateAccount;

			return ['rate' => $rate, 'amount' => $eOperation->getSignedAmount() * $rate / 100, 'currency' => self::CURRENCY, 'isRateToCheck' => $isRateToCheck];

		});

	}

	/** Une entrée par taux, sans celles qu'une écriture inverse ramène à zéro. */
	private static function sumAutoLiquidationDue(array $lines): array {

		$due = [];

		foreach($lines as $line) {

			$key = $line['rate'].'-'.(int)$line['isRateToCheck'];

			$due[$key] ??= array_replace($line, ['amount' => 0.0]);
			$due[$key]['amount'] += $line['amount'];

		}

		$due = array_map(fn(array $line) => array_replace($line, ['amount' => round($line['amount'], 2)]), $due);

		return array_values(array_filter($due, fn(array $line) => $line['amount'] !== 0.0));

	}

	/**
	 * Le taux du compte de charge ou d'immobilisation d'une pièce autoliquidée, pour l'écriture comme pour la fiche. `NULL`
	 * quand le compte n'est pas choisi, n'en donne pas ou donne 0 % : le taux normal en tient lieu, un service autoliquidé
	 * étant taxé même acheté sur un compte qui ne l'est pas d'ordinaire.
	 */
	private static function getAutoLiquidationRate(?string $accountLabel, \financialYear\FinancialYear $eFinancialYear): ?float {

		$eAccount = ($accountLabel === NULL) ? new \account\Account() : \account\AccountLib::askByClassOrParent($accountLabel, $eFinancialYear);
		$rate = $eAccount->empty() ? NULL : \journal\PatternLine::getAccountVatRate($eAccount['class']);

		return ($rate === 0.0) ? NULL : $rate;

	}

	/**
	 * Le taux normal de la zone, que la structure soit redevable ou non : `ProductSetting::getStandardVatRate()`
	 * rend 0 % à une structure en franchise, qui doit pourtant la TVA d'une pièce autoliquidée.
	 */
	private static function getStandardRate(\structure\Structure $eStructure): ?float {
		return \product\ProductSetting::getVatRates($eStructure)[\product\ProductSetting::getStandardVat($eStructure)];
	}

	/**
	 * Une pièce autoliquidée (CGI, art. 283, 2 et 2 bis ; repris au 1er janvier 2027 par CIBS, art. L215-5,
	 * pour un service, et par CIBS, art. L215-2, pour une acquisition de biens) ne facture pas de TVA : le
	 * montant payé est le HT, et la TVA due par la structure se calcule dessus, au taux du compte
	 * (`getAutoLiquidationRate()`), ou au taux normal. Ce taux n'est qu'une proposition, la loi fixant le taux
	 * d'après le bien ou le service : la grille le corrige comme toute autre ligne. Une zone sans taux normal
	 * ne calcule aucune TVA, et la ligne part à 0 €, à compléter dans la grille.
	 *
	 * Une pièce qui facture une TVA ne passe pas ici, même avec la mention, ni une vente
	 * (`Proof::isAutoLiquidated()`). Une pièce qu'une structure en franchise n'autoliquide pas d'office,
	 * acquisition intracommunautaire sans redevabilité récente ou fournisseur établi en France, n'y passe que si
	 * elle a mis la mention elle-même : la lecture ne la lui pose pas (`ReadLib::isAutoLiquidation()`).
	 *
	 * Assujettie, la structure la déclare et la déduit : une ligne en `VAT_AUTO_LIQUIDATION`, dont
	 * l'enregistrement tire la TVA due (4452) et la TVA déductible (445662). En franchise
	 * (CGI, art. 293 E, I ; repris au 1er janvier 2027 par CIBS, art. L221-4, et CIBS, art. L233-21), elle la
	 * doit sans pouvoir la déduire : la TVA s'ajoute à la charge, et une ligne de 4452 de sens contraire la
	 * porte, parce que l'enregistrement d'une structure en franchise ne tire aucune ligne de TVA. Les lignes
	 * font ensemble le montant payé dans les deux cas.
	 *
	 * Au livre des recettes, en franchise, seul le montant payé s'inscrit : le livre suit l'argent et ne tient pas
	 * de dette, dont la fiche du justificatif garde le montant (`getAutoLiquidationDue()`). La TVA versée ensuite à
	 * l'État va au compte de la charge d'origine, ou de l'immobilisation. C'est un choix (décidé le 2026-12-24),
	 * aucun texte lu ne fixant ce compte pour un livre des recettes ; il suit la règle d'une comptabilité complète,
	 * où une taxe non récupérable entre dans le prix d'achat (PCG, art. 213-31 et 213-8).
	 */
	private static function getOperationsAutoLiquidation(Proof $eProof, ?string $accountLabel, ?bool $hasVat, float $amount, string $type, string $description, ?string $date, \financialYear\FinancialYear $eFinancialYear): \Collection {

		$rate = self::getAutoLiquidationRate($accountLabel, $eFinancialYear) ?? self::getStandardRate(\structure\Structure::getConnected());
		$vat = ($rate === NULL) ? 0.0 : round($amount * $rate / 100, 2);

		$cOperation = new \Collection();

		if($hasVat === TRUE) {

			$eOperation = self::getOperation($eProof, $accountLabel, $type, $amount, $vat, $rate, $description, $date, $eFinancialYear, $hasVat);
			$eOperation['vatRule'] = \journal\Operation::VAT_AUTO_LIQUIDATION;
			$eOperation['amountIncludingVAT'] = $amount;

			$cOperation[] = $eOperation;

			return $cOperation;

		}

		if($eFinancialYear->isCashReceipts()) {
			$cOperation[] = self::getOperation($eProof, $accountLabel, $type, $amount, NULL, NULL, $description, $date, $eFinancialYear, $hasVat);
			return $cOperation;
		}

		$cOperation[] = self::getOperation($eProof, $accountLabel, $type, round($amount + $vat, 2), NULL, NULL, $description, $date, $eFinancialYear, $hasVat);

		if($vat !== 0.0) {

			$typeVat = match($type) {
				\journal\Operation::DEBIT => \journal\Operation::CREDIT,
				\journal\Operation::CREDIT => \journal\Operation::DEBIT,
			};

			$cOperation[] = self::getOperation($eProof, \account\AccountLabelLib::pad(\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS), $typeVat, $vat, NULL, NULL, $description, $date, $eFinancialYear, $hasVat);

		}

		return $cOperation;

	}

	/**
	 * Le compte habituel du tiers, avec la même règle qu'une opération bancaire (L3-1). Deux taux lus
	 * sans TTC qui retombe ne proposent pas de compte : la saisie repart vide (planche 9, d3). Un
	 * justificatif déjà écrit n'en propose pas non plus, sa charge étant passée (L3-17). `$eFinancialYear` est
	 * l'exercice où la charge s'écrit, vide pour une ligne de caisse qu'aucun exercice ne couvre. `$accounts`, lu
	 * par `CashflowLib::suggestChargeAccountsByThirdParties()` pour une page qui montre plusieurs justificatifs,
	 * évite de relire le compte habituel de chaque tiers.
	 */
	public static function getAccountLabel(Proof $eProof, string $fill, \financialYear\FinancialYear $eFinancialYear, ?array $accounts = NULL): ?string {

		if(
			$fill === self::WRITTEN or
			($fill === self::AMOUNT_MISMATCH and count(self::getRates($eProof)) > 1)
		) {
			return NULL;
		}

		if($eProof->isSocialContribution()) {
			return self::getSocialContributionAccountLabel($eProof, $eFinancialYear);
		}

		if($accounts !== NULL) {
			return $eProof['thirdParty']->empty() ? NULL : ($accounts[$eProof['thirdParty']['id']] ?? NULL);
		}

		return \bank\CashflowLib::suggestChargeAccountByThirdParty($eProof['thirdParty']);

	}

	/**
	 * Le compte d'un appel de cotisations sociales, proposé seulement quand il est certain (décidé le
	 * 2026-11-13) :
	 * - l'associé reconnu par la lecture se porte à son sous-compte, qui se relit ici et doit être encore
	 *   unique ; s'il ne l'est plus, rien ne se propose, le compte habituel de l'organisme pouvant être
	 *   celui d'un autre associé ;
	 * - sinon le compte habituel de l'organisme, sauf s'il est le sous-compte ouvert à quelqu'un d'autre
	 *   que l'organisme, dont la lecture n'a pas reconnu le nom ;
	 * - sinon le 646 pour un entrepreneur individuel, seul à cotiser ; une société, ou une structure dont
	 *   la forme ne se lit pas, choisit le compte de l'associé. La forme est celle de l'exercice où la charge
	 *   s'écrit : après un changement de forme, une cotisation d'un exercice tenu en entreprise individuelle
	 *   garde le 646. Sans exercice, la forme de la structure.
	 */
	private static function getSocialContributionAccountLabel(Proof $eProof, \financialYear\FinancialYear $eFinancialYear): ?string {

		$eProof->expects(['associate', 'thirdParty']);

		if($eProof['associate']->notEmpty()) {

			$classes = \account\AccountLib::getSocialChargeClassesByThirdParty([$eProof['associate']['id']])[$eProof['associate']['id']] ?? [];

			return (count($classes) === 1) ? \account\AccountLabelLib::pad($classes[0]) : NULL;

		}

		$accountLabel = \bank\CashflowLib::suggestChargeAccountByThirdParty($eProof['thirdParty']);

		if($accountLabel !== NULL) {

			foreach(\account\AccountLib::getSocialChargeClassesByThirdParty() as $thirdParty => $classes) {

				$isOwnedByOther = (
					$thirdParty !== $eProof['thirdParty']['id'] and
					in_array($accountLabel, array_map(\account\AccountLabelLib::pad(...), $classes), TRUE)
				);

				if($isOwnedByOther) {
					return NULL;
				}

			}

			return $accountLabel;

		}

		if(WithoutProofLib::getKind($eFinancialYear->empty() ? \structure\Structure::getConnected() : $eFinancialYear) === WithoutProofLib::INDIVIDUAL) {
			return \account\AccountLabelLib::pad(\account\AccountSetting::PERSONAL_SOCIAL_CHARGE_CLASS);
		}

		return NULL;

	}

	/**
	 * Le contrôle de cohérence se fait en valeur absolue, comme le TTC : un avoir porte des bases et
	 * des TVA négatives.
	 *
	 * La lecture peut rendre une TVA sans sa base, et une TVA saisie n'en porte pas : les bases
	 * absentes se calculent, quand le TTC est connu (G1-3, G3-13). La base se calcule ici, à chaque
	 * lecture, et ne s'écrit jamais : une base lue n'est donc jamais réécrite, l'écart avec le TTC
	 * restant le signal au-delà de l'arrondi d'un ticket (`absorbRounding()`), et la base calculée suit
	 * toute correction du TTC ou de la TVA, par la fiche comme par une relecture. Une base qui ne se
	 * calcule pas vaut 0, et `getFill()` signale l'écart.
	 */
	public static function getRates(Proof $eProof): array {

		$eProof->expects(['nature', 'amount', 'vatByRate']);

		// Une nature sans TVA garde en base celle lue sous une autre nature, pour la rendre si la nature est
		// rendue (`Proof::getPropertiesOutsideNature()`) : elle ne s'écrit pas
		if($eProof->hasNatureProperty('vatByRate') === FALSE) {
			return [];
		}

		$rates = [];

		foreach($eProof['vatByRate'] ?? [] as $rate) {

			$rates[] = [
				'rate' => (float)$rate['rate'],
				'base' => ($rate['base'] === NULL) ? NULL : round(abs((float)$rate['base']), 2),
				'amount' => round(abs((float)$rate['amount']), 2),
			];

		}

		return array_map(fn(array $rate) => ['base' => $rate['base'] ?? 0.0] + $rate, self::absorbRounding($eProof['amount'], self::computeBases($eProof['amount'], $rates)));

	}

	/**
	 * Un ticket arrondit chaque ligne au centime et imprime des totaux qui ne retombent pas toujours sur le
	 * TTC : 68,40 € HT et 13,68 € de TVA pour 82,07 €. Un écart d'un centime au plus par taux lu n'est que
	 * cet arrondi : le TTC et la TVA lus se gardent, et la base du taux le plus fort prend l'écart, pour
	 * que le HT soit le TTC moins la TVA. Le taux le plus fort et non la plus grosse base, comme
	 * `computeBases()` : la règle a été arrêtée ainsi le 2026-12-12, et sur un seul taux, le cas des tickets,
	 * les deux se confondent. Au-delà, ou quand une base manque encore, rien ne bouge, et `getFill()`
	 * signale l'écart (CL-18).
	 */
	private static function absorbRounding(?float $amount, array $rates): array {

		if(
			$amount === NULL or
			$rates === [] or
			in_array(NULL, array_column($rates, 'base'), TRUE)
		) {
			return $rates;
		}

		$gap = (int)round((abs($amount) - array_sum(array_map(fn(array $rate) => $rate['base'] + $rate['amount'], $rates))) * 100);

		if($gap === 0 or abs($gap) > count($rates)) {
			return $rates;
		}

		$strongest = array_key_first($rates);

		foreach($rates as $key => $rate) {

			if(
				$rate['rate'] > $rates[$strongest]['rate'] or
				($rate['rate'] === $rates[$strongest]['rate'] and $rate['base'] > $rates[$strongest]['base'])
			) {
				$strongest = $key;
			}

		}

		$base = round($rates[$strongest]['base'] + $gap / 100, 2);

		if($base < 0.0) {
			return $rates;
		}

		$rates[$strongest]['base'] = $base;

		return $rates;

	}

	/**
	 * Le HT est le TTC moins la TVA de tous les taux. La base absente d'un taux non nul vaut sa TVA
	 * divisée par son taux, au centime, et l'écart d'arrondi avec le HT va sur la plus grosse d'entre
	 * elles, pour que le HT et la TVA fassent le TTC. Un taux à 0 % sans base reçoit le HT restant :
	 * à deux, rien ne dit comment le partager, et rien ne se calcule. Un HT nul ou une base négative
	 * disent que la TVA ne tient pas dans le TTC, et rien ne se calcule non plus.
	 */
	private static function computeBases(?float $amount, array $rates): array {

		$missing = array_keys(array_filter($rates, fn(array $rate) => $rate['base'] === NULL));

		if($amount === NULL or $missing === []) {
			return $rates;
		}

		$zero = array_values(array_filter($missing, fn(int $key) => $rates[$key]['rate'] === 0.0));

		if(count($zero) > 1) {
			return $rates;
		}

		$total = round(abs($amount) - array_sum(array_column($rates, 'amount')), 2);

		if($total <= 0.0) {
			return $rates;
		}

		$computed = $rates;
		$largest = NULL;

		foreach($missing as $key) {

			if($rates[$key]['rate'] === 0.0) {
				continue;
			}

			$computed[$key]['base'] = round($rates[$key]['amount'] * 100 / $rates[$key]['rate'], 2);

			if($largest === NULL or $computed[$key]['base'] > $computed[$largest]['base']) {
				$largest = $key;
			}

		}

		$remaining = round($total - array_sum(array_map(fn(array $rate) => $rate['base'] ?? 0.0, $computed)), 2);

		if($zero !== []) {
			$computed[$zero[0]]['base'] = $remaining;
		} else if($largest !== NULL) {
			$computed[$largest]['base'] = round($computed[$largest]['base'] + $remaining, 2);
		}

		foreach($missing as $key) {

			if($computed[$key]['base'] < 0.0) {
				return $rates;
			}

		}

		return $computed;

	}

	/**
	 * Une écriture proposée, dont la règle de TVA suit le compte. Au livre, une ligne sans compte prend la règle
	 * de la ligne que propose d'office une opération bancaire, d'après `$hasVat`, l'assujettissement à la date de
	 * l'écriture que l'appelant a déjà lu : la pièce lue ne doit pas laisser une ligne sans règle là où la saisie
	 * sans pièce en a une.
	 */
	private static function getOperation(Proof $eProof, ?string $accountLabel, string $type, float $base, ?float $vat, ?float $rate, string $description, ?string $date, \financialYear\FinancialYear $eFinancialYear, ?bool $hasVat): \journal\Operation {

		// Le plan mémoïsé de l'exercice, sans requête : une page prépare les écritures de chacune de ses propositions
		$eAccount = ($accountLabel === NULL) ? new \account\Account() : \account\AccountLib::askByClassOrParent($accountLabel, $eFinancialYear);

		$eOperation = new \journal\Operation([
			'fromPattern' => TRUE,
			'account' => $eAccount,
			'accountNumber' => $eAccount->empty() ? NULL : $eAccount['class'],
			'accountLabel' => $eAccount->empty() ? NULL : $accountLabel,
			'description' => $description,
			'document' => $eProof->getNumberDocument(),
			'type' => $type,
			'amount' => $base,
			'amountIncludingVAT' => round($base + ($vat ?? 0.0), 2),
			'date' => $date,
			'financialYear' => $eFinancialYear,
			'thirdParty' => $eProof['thirdParty'],
			'vatRate' => $rate ?? 0.0,
			'vatAmount' => $vat ?? 0.0,
			'vatKept' => ($rate === NULL) ? NULL : \journal\Operation::VAT_KEPT_RATE,
		]);

		// La règle de `AccountLib::getVatRule()`, sans relire l'historique de configuration : 0 % pour une structure
		// non redevable, celle du compte sinon, y compris quand l'assujettissement est inconnu à la date
		if($eAccount->notEmpty()) {
			$eOperation['vatRule'] = ($hasVat === FALSE) ? \journal\Operation::VAT_0 : \account\AccountLib::getVatRuleByClass($eAccount, $eFinancialYear);
		} else if($eFinancialYear->notEmpty() and $eFinancialYear->isCashReceipts()) {
			$eOperation['vatRule'] = \journal\CashReceiptsBookLib::getDefaultVatRule($hasVat === TRUE);
		}

		return $eOperation;

	}

}
?>

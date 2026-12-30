<?php
namespace proof;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Un justificatif payé par un associé (lot associe-payeur-401 du chantier pieces-justificatives) :
 * - à l'engagement, la facture s'écrit à la date de la pièce au 401 de son fournisseur, et le paiement à la
 *   date de « Payé le », au journal des opérations diverses, du 401 au compte courant de l'associé, les deux
 *   lignes du 401 lettrées ; un avoir se règle dans l'autre sens, et l'associé peut avoir avancé la somme ;
 * - la TVA d'une prestation payée un autre jour attend au 44589 et passe au 44566 dans le règlement, que la
 *   déclaration lit à sa date ; celle d'un bien se déduit à la facture, et celle d'un avoir réduit la
 *   déduction à la date de l'avoir ;
 * - un paiement dans l'exercice suivant s'y écrit sans lettre, et l'ouverture le lettre avec l'à-nouveau ;
 * - sans fournisseur, la saisie reste au compte courant, à la date de la pièce ;
 * - en trésorerie, une seule écriture, au compte courant de l'associé, datée de « Payé le » ;
 * - à l'écran, « Payé le » dans l'exercice suivant laisse partir le formulaire, « Même date » cochée ou non, quels que
 *   soient les gestes d'avant et l'ordre des réponses, et un autre payeur retrouve les dates et les bornes du
 *   justificatif ; à l'engagement, « Payé le » ne touche pas la grille ;
 * - une facture d'aucun exercice ouvert laisse « Payé le » à remplir, sans toucher aux dates tapées dans la grille, et
 *   l'enregistrement le demande ;
 * - « Payé le » dans un exercice clos est refusé ; le livre des recettes ne propose pas de saisie ;
 * - « Payé le » dans un exercice d'une autre forme juridique : la forme de cet exercice décide de l'associé.
 *
 * Une facture dont la TVA est passée au 44566 avec son règlement ne se modifie ni ne se supprime plus (lot
 * facture-reglee) : la TVA serait déduite à la facture et au règlement. Le libellé, la pièce et le tiers se corrigent
 * toujours, et le règlement supprimé rouvre la facture, dont la TVA attend encore au 44589.
 *
 * Les refus se jugent par checkJournal(), avant que l'action écrive.
 *
 * Lancement : dev/test package=proof file=AssociatePayer
 */
class AssociatePayerTest extends ProofFixtureTest {

	use \util\ScreenNodeFixture;

	const DATE = '2026-10-15 10:00:00';
	const DATE_PROOF = '2026-06-10';
	const DATE_OTHER = '2026-07-20';
	const DATE_BEFORE = '2026-05-04';
	const DATE_CLOSED = '2025-12-20';
	const DATE_NEXT = '2027-01-15';
	const DATE_PROOF_NEXT = '2027-02-10';
	const DATE_DECEMBER = '2026-12-29';
	const DATE_JANUARY = '2027-01-05';
	const DATE_WITHOUT_YEAR = '2028-01-05';

	const SUPPLIER = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
	const ACCOUNT_SERVICE = '6226';
	const ACCOUNT_GOODS = '602';
	const ACCOUNT_ASSOCIATE = \account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS;

	// Une société de la liste des formes juridiques (`\cash\CashSetting::SOCIETY_LEGAL_CATEGORIES`)
	const LEGAL_CATEGORY_COMPANY = \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL;

	/** La réponse de la dernière saisie passée par la page, dont l'adresse d'arrivée se lit. */
	private ?\Action $action = NULL;

	public function setUp(): void {
		parent::setUp();
		$this->setClock(self::DATE);
	}

	public function testEachRegime(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);

				$regime = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
					$this->checkCashReceipts($regime, $hasVat);
				} else if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
					$this->checkAccrualSameDay($regime, $hasVat);
					$this->checkAccrualOtherDay($regime, $hasVat, self::ACCOUNT_SERVICE);
					$this->checkAccrualOtherDay($regime, $hasVat, self::ACCOUNT_GOODS);
					$this->checkAccrualCreditNote($regime, $hasVat);
					$this->checkAccrualAdvance($regime, $hasVat);
					$this->checkAccrualAdvanceService($regime, $hasVat);
					$this->checkAccrualAdvancePreviousYear($regime, $hasVat);
					$this->checkAccrualWithoutSupplierAccount($regime, $hasVat);
					$this->checkAccrualAssociateAccountMissing($regime, $hasVat);
					$this->checkAccrualNextYear($regime, $hasVat);
					$this->checkAccrualWithoutSupplier($regime, $hasVat);
					$this->checkAccrualRefusals($regime, $hasVat);
					$this->checkPaidInAnotherForm($regime, $hasVat);
				} else {
					$this->checkCash($regime, $hasVat);
					$this->checkCashNextYear($regime, $hasVat);
					$this->checkCashRefusals($regime, $hasVat);
					$this->checkPaidInAnotherForm($regime, $hasVat);
				}

			}

		});

	}

	/**
	 * En trésorerie, la grille suit « Payé le » hors de l'exercice du justificatif. Chaque état dit si le navigateur laisse
	 * partir le formulaire, les dates qu'il enverrait et la date commune.
	 */
	public function testScreenFollowsPaidAtInCash(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $hasVat);
			$this->getFinancialYearNext();

			[$screen, $answers, $eProof] = $this->createScreen($hasVat);

			$january = [TRUE, [self::DATE_JANUARY], self::DATE_JANUARY];
			$december = [TRUE, [self::DATE_DECEMBER], self::DATE_DECEMBER];
			$bounds = [['2026-01-01', '2026-12-31']];

			foreach(['"Même date" cochée' => 'true', '"Même date" décochée' => 'false'] as $case => $isCommon) {

				$label = ($hasVat ? 'assujettie' : 'non assujettie').', '.$case.' : ';

				// La grille, les bornes et le choix de la case, posés avant chaque suite de gestes
				$play = fn(string $scenario): array => $this->playPaidAt($screen, $answers, 'setCommon('.$isCommon.'); '.$scenario);

				$this->assertEquals([$january, $january, $january], $play('
					const states = [];
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					states.push(getState());
					await choosePayer("associate");
					states.push(getState());
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					states.push(getState());
					return states;
				'), $label.'« Payé le » en janvier, avant ou après le choix de l\'associé, date la grille, et le formulaire part');

				$this->assertEquals([TRUE, $january], $play('
					const isAssociate = get(".proof-paid-at").classList.contains("hide") === false;
					type(paidAt(), "'.self::DATE_JANUARY.'");
					return [isAssociate, getState()];
				'), $label.'un associé coché à l\'ouverture, « Payé le » est le premier geste');

				$this->assertEquals([$january, $january], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					const states = [];
					for(let i = 0; i < 2; i++) {
						toggle();
						states.push(getState());
					}
					return states;
				'), $label.'la case basculée puis remise garde les dates de janvier');

				$this->assertEquals([$january, $january, $january], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					await add();
					const states = [getState()];
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					states.push(getState());
					remove();
					states.push(getState());
					return states;
				'), $label.'une écriture ajoutée puis retirée prend la date et n\'arrête pas le formulaire');

				$this->assertEquals([$january, 2], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					await receive(answers.pattern);
					return [getState(), getDates().length];
				'), $label.'les écritures d\'une trame rendues par le serveur prennent la date');

				$this->assertEquals([$december, $january], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					const states = [getState()];
					type(paidAt(), "'.self::DATE_JANUARY.'");
					states.push(getState());
					return states;
				'), $label.'ramené en décembre, « Payé le » ramène les dates');

				$this->assertEquals([$december, $bounds, $december, $bounds, $december, self::DATE_DECEMBER], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					await add();
					click(getPayer("employee"));
					const states = [getState(), getBounds()];
					await reply(answers.employee);
					states.push(getState(), getBounds());
					await add(3);
					states.push(getState(), paidAt().value);
					return states;
				'), $label.'un autre payeur rend les dates et les bornes du justificatif, écriture ajoutée comprise, avant et après la réponse');

				$this->assertEquals([$january, $january, $december, $bounds, $january], $play('
					await choosePayer("employee");
					click(getPayer("other"));
					type(paidAt(), "'.self::DATE_JANUARY.'");
					await cut(requests.length - 1);
					await wait(0);
					const states = [getState()];
					await receive(answers.refused);
					states.push(getState());
					click(getPayer("employee"));
					await cut(requests.length - 1);
					await wait(0);
					states.push(getState(), getBounds());
					click(getPayer("employee"));
					click(getPayer("associate"));
					type(paidAt(), "'.self::DATE_JANUARY.'");
					await answer(requests.length - 1, answers.associate);
					await answer(requests.length - 2, answers.employee);
					await wait(0);
					states.push(getState());
					return states;
				'), $label.'le payeur coché décide des dates, que la réponse manque, soit refusée ou soit dépassée');

				$this->assertEquals([[FALSE, $bounds], [FALSE, $bounds], [TRUE, $bounds]], $play('
					const states = [];
					typePayment("'.self::DATE_JANUARY.'");
					states.push([isValid(), getBounds()]);
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					typePayment("'.self::DATE_JANUARY.'");
					await receive(answers.refused);
					states.push([isValid(), getBounds()]);
					typePayment("'.self::DATE_DECEMBER.'");
					states.push([isValid(), getBounds()]);
					return states;
				'), $label.'« Payé le » dans l\'exercice de la facture, une date de paiement en janvier arrête le formulaire');

				$this->assertEquals([FALSE, ['', self::DATE_JANUARY]], $play('
					typePayment("'.self::DATE_JANUARY.'");
					await receive(answers.refused);
					return [isValid(), getPayments().map(date => date === "'.self::DATE_DECEMBER.'" ? "" : date)];
				'), $label.'tapée avant la première réponse du serveur, la date de paiement reste et arrête le formulaire');

				$this->assertEquals([[['', '']], $bounds, $bounds], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					const states = [getBounds()];
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					states.push(getBounds());
					type(paidAt(), "'.self::DATE_JANUARY.'");
					type(paidAt(), "");
					states.push(getBounds());
					return states;
				'), $label.'les bornes tombent avec « Payé le » hors de l\'exercice, et reviennent quand il y rentre ou qu\'il est vidé');

				$this->assertEquals([[self::DATE_JANUARY], [self::DATE_JANUARY], [self::DATE_JANUARY], [self::DATE_DECEMBER], [''], ['']], $play('
					await choosePayer("other");
					typePayment("2026-12-20");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					const states = [getPayments()];
					await add();
					states.push(getPayments());
					await receive(answers.pattern);
					states.push(getPayments());
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					states.push(getPayments());
					click(getPayer("employee"));
					states.push(getPayments());
					await reply(answers.employee);
					states.push(getPayments());
					return states;
				'), $label.'la date de paiement suit « Payé le », tapée ou non, ajoutée ou rendue par le serveur, et redevient vide sous un autre payeur');

				$this->assertEquals([[self::DATE_DECEMBER], self::DATE_DECEMBER], $play('
					await choosePayer("employee");
					await choosePayer("other");
					return [getPayments(), paidAt().value];
				'), $label.'la ligne du payeur que le serveur rend prend « Payé le » en date de paiement, même à la date de la facture');

				$this->assertEquals([[TRUE, [''], ''], $december, self::DATE_DECEMBER], $play('
					await choosePayer("other");
					type(paidAt(), "");
					const states = [getState()];
					await choosePayer("employee");
					states.push(getState(), paidAt().value);
					return states;
				'), $label.'« Payé le » effacé vide la grille, et un autre payeur retrouve les dates du justificatif');

				// Une ligne que le serveur rend pendant que la personne a daté une écriture à la main laisse cette date, que le serveur refusera
				$this->assertEquals([TRUE, [self::DATE_JANUARY, self::DATE_OTHER]], array_slice($play('
					await choosePayer("other");
					setCommon(false);
					type(paidAt(), "'.self::DATE_JANUARY.'");
					type(get(`[name="date[1]"]`), "'.self::DATE_OTHER.'");
					await receive(answers.refused);
					return getState();
				'), 0, 2), $label.'une réponse sans ligne neuve garde la date tapée');

				foreach(['aucun exercice' => self::DATE_WITHOUT_YEAR, 'un exercice clos' => self::DATE_CLOSED] as $year => $date) {

					[$state, $sent] = $play('
						await choosePayer("other");
						type(paidAt(), "'.$date.'");
						return [getState(), getSent()];
					');

					$this->assertEquals([TRUE, [$date], $date], $state, $label.'dans '.$year.', le formulaire part');
					$this->assertEquals(['Operation::paidAt.financialYear'], $this->checkSent($eProof, $sent), $label.'dans '.$year.', c\'est le serveur qui refuse');

				}

				[$state, $sent] = $play('
					await choosePayer("employee");
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_JANUARY.'");
					return [getState(), getSent()];
				');

				$this->assertEquals($january, $state, $label.'le formulaire part au 5 janvier');
				$this->assertEquals([], $this->checkSent($eProof, $sent), $label.'le serveur accepte ce que l\'écran envoie');

			}

			// La dernière saisie de la boucle, enregistrée par la page
			$action = $this->runPage('doCreate', 'POST', $this->getSentInput($sent));
			$this->assertEquals([], $this->getActionFails($action), 'la page enregistre ce que l\'écran envoie');

			$cOperation = $this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash']);
			$classes = array_filter([self::ACCOUNT_SERVICE, $hasVat ? \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT : NULL, self::ACCOUNT_ASSOCIATE]);

			$this->assertEquals([self::DATE_JANUARY], array_values(array_unique($cOperation->getColumn('date'))), 'toutes les lignes sont au jour du paiement');
			$this->assertEquals([self::DATE_JANUARY], array_values(array_unique(\journal\Operation::model()->select(['id', 'paymentDate'])->whereHash($cOperation->first()['hash'])->getCollection()->makeArray(fn(\journal\Operation $eOperation) => $eOperation['paymentDate']))), 'leur date de paiement aussi');
			$this->assertEquals(array_fill(0, count($classes), 1), array_values(array_map(fn(string $class): int => count($this->getLines($cOperation, $class)), $classes)), 'la charge, sa TVA et le compte courant y sont');

		}

	}

	/** À l'engagement, seul le règlement prend « Payé le » : la grille garde la date et les bornes de la facture. */
	public function testScreenKeepsTheInvoiceDateInAccrual(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $hasVat);

			[$screen, $answers] = $this->createScreen($hasVat);

			// Une écriture ajoutée reçoit du serveur les bornes de l'exercice affiché, qui n'est pas forcément celui de la facture
			$play = fn(string $paidAt): array => $this->playPaidAt($screen, $answers, '
				setCommon(true);
				await choosePayer("other");
				type(paidAt(), "'.$paidAt.'");
				const states = [getState(), getBounds()];
				await add();
				states.push(getState(), getBounds());
				return states;
			');

			$label = $hasVat ? 'assujettie' : 'non assujettie';
			$states = $play(self::DATE_JANUARY);

			$this->assertEquals([[TRUE, [self::DATE_DECEMBER], self::DATE_DECEMBER], [['2026-01-01', '2026-12-31']]], array_slice($states, 0, 2), $label.' : la grille reste à la facture, dans les bornes de son exercice');
			$this->assertEquals($play(self::DATE_DECEMBER), $states, $label.' : « Payé le » en janvier n\'y change rien, écriture ajoutée comprise');

		}

	}

	/**
	 * En trésorerie, une facture d'un exercice clos ouvre « Payé le » et la grille à vide. Tant que « Payé le » n'a rien reçu,
	 * une date tapée dans la grille reste, date de paiement comprise, quel que soit le payeur choisi.
	 */
	public function testScreenOpensPaidAtEmptyOutsideOpenYears(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $hasVat);

			[$screen, $answers, $eProof] = $this->createScreen($hasVat, self::DATE_CLOSED);

			foreach(['"Même date" cochée' => 'true', '"Même date" décochée' => 'false'] as $case => $isCommon) {

				$label = ($hasVat ? 'assujettie' : 'non assujettie').', '.$case.' : ';

				// La date tapée se lit sur la charge, que le changement de payeur ne rend pas, et sur toute la grille quand elle est commune
				$play = fn(string $scenario): array => $this->playPaidAt($screen, $answers, '
					const isCommon = '.$isCommon.';
					const getCharge = () => [get(`[name="date[1]"]`).value, get(`[name="paymentDate[1]"]`).value];
					const getTyped = () => [paidAt().value, ...getCharge(), ...(isCommon ? [getDates().length, ...new Set(getDates()), ...getPayments()] : [])];
					const typeGrid = value => type(get(isCommon ? `[name="commonDate"]` : `[name="date[1]"]`), value);
					setCommon(isCommon);
					'.$scenario);

				$getTyped = fn(string $paidAt, string $date): array => [$paidAt, $date, $date, ...(($isCommon === 'true') ? [2, $date, $date] : [])];

				$this->assertEquals([TRUE, '', [TRUE, [''], '']], $play('
					return [get(".proof-paid-at").classList.contains("hide") === false, paidAt().value, getState()];
				'), $label.'un associé coché à l\'ouverture, « Payé le » et la grille sont vides');

				$typed = $getTyped('', self::DATE_OTHER);

				$this->assertEquals([$typed, $typed, $typed], $play('
					await choosePayer("employee");
					typeGrid("'.self::DATE_OTHER.'");
					const states = [getTyped()];
					await choosePayer("other");
					states.push(getTyped());
					await choosePayer("employee");
					states.push(getTyped());
					return states;
				'), $label.'la date tapée dans la grille reste en choisissant l\'associé, puis en le quittant');

				$this->assertEquals([[TRUE, [self::DATE_OTHER], self::DATE_OTHER], [TRUE, [''], ''], [TRUE, [self::DATE_DECEMBER], self::DATE_DECEMBER], [TRUE, [''], '']], $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_OTHER.'");
					const states = [getState()];
					type(paidAt(), "");
					states.push(getState());
					type(paidAt(), "'.self::DATE_DECEMBER.'");
					states.push(getState());
					await choosePayer("employee");
					states.push(getState());
					return states;
				'), $label.'la grille suit « Payé le » rempli, effacé puis rempli, et un autre payeur lui rend ses dates vides');

				[$state, $sent] = $play('
					await choosePayer("other");
					typeGrid("'.self::DATE_OTHER.'");
					return [isValid(), getSent()];
				');

				$this->assertEquals(TRUE, $state, $label.'« Payé le » vide, le formulaire part');
				$this->assertEquals(['Operation::paidAt.check'], $this->checkSent($eProof, $sent), $label.'et le serveur demande la date du paiement');

				$sent = $play('
					await choosePayer("other");
					type(paidAt(), "'.self::DATE_OTHER.'");
					return [getSent()];
				')[0];

				$this->assertEquals([], $this->checkSent($eProof, $sent), $label.'« Payé le » rempli, le serveur accepte');

			}

		}

	}

	/** « Payé le » d'une pièce d'aucun exercice ouvert, dans chaque régime, et d'une pièce d'un exercice ouvert, où rien ne change. */
	public function testEachRegimePaidAtOutsideOpenYears(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
				$this->setRegime($accountingMode, \financialYear\FinancialYear::CASH, $hasVat);
				$this->checkCashReceipts('livre des recettes'.($hasVat ? ', assujettie' : ', non assujettie'), $hasVat);
				return;
			}

			foreach([\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH] as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);

				$regime = $accountingType.($hasVat ? ', assujettie' : ', non assujettie');
				$class = (string)$this->createAssociateAccount()['class'];

				foreach(['un exercice clos' => self::DATE_CLOSED, 'aucun exercice' => self::DATE_WITHOUT_YEAR] as $year => $date) {

					foreach([FALSE => 'facture', TRUE => 'avoir'] as $credit => $document) {

						$credit = (bool)$credit;
						$label = $regime.', '.$document.' dans '.$year.' : ';

						[$eProof, $eThirdParty] = $this->createProof($hasVat, credit: $credit, date: $date);

						$this->assertEquals(NULL, $this->readPaidAt($eProof), $label.'« Payé le » est à remplir');

						foreach(['' => 'Operation::paidAt.check', $date => 'Operation::paidAt.financialYear'] as $paidAt => $fail) {
							$fw = $this->checkInput($eProof, $class, $this->getInput($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, $paidAt, credit: $credit, dateGrid: self::DATE_OTHER));
							$this->assertEquals([[$fail, [$credit]]], array_map(fn(array $refused) => [$refused[1], $refused[2]], $fw->get()), $label.(($paidAt === '') ? 'laissé vide, il est demandé' : 'rempli à cette date, elle est refusée'));
						}

						$this->assertEquals([], $this->check($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, dateGrid: self::DATE_OTHER, credit: $credit), $label.'rempli dans l\'exercice ouvert, il est accepté');

					}

				}

				[$eProof, $eThirdParty] = $this->createProof($hasVat);

				$this->assertEquals(self::DATE_PROOF, $this->readPaidAt($eProof), $regime.' : une facture d\'un exercice ouvert donne sa date à « Payé le »');
				$this->assertEquals([], $this->check($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, '', dateGrid: self::DATE_PROOF), $regime.' : vidé, il reprend cette date');

				// Une facture d'un exercice clos, enregistrée une fois « Payé le » rempli : sa TVA y est si la structure est assujettie
				[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat, date: self::DATE_CLOSED);

				$action = $this->runPage('doCreate', 'POST', $this->getInput($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, dateGrid: self::DATE_OTHER));
				$this->assertEquals([], $this->getActionFails($action), $regime.' : la facture de l\'exercice clos est enregistrée');

				$cOperation = $this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash']);

				$this->assertEquals([self::DATE_OTHER], array_values(array_unique($cOperation->getColumn('date'))), $regime.' : à la date indiquée');
				$this->assertEquals($hasVat ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperation, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : avec sa TVA déductible, si la structure est assujettie');

			}

		});

	}

	/** La date que la saisie donne d'elle-même à « Payé le ». */
	private function readPaidAt(Proof $eProof): ?string {

		$eProofRead = WritingLib::getProof($eProof['id']);

		return WritingLib::prepareJournal($eProofRead, WritingLib::getFinancialYearForJournal($eProofRead, $this->getFinancialYear()))['paidAt'];

	}

	/**
	 * La saisie ouverte depuis une facture, de décembre par défaut, et ce que le serveur répond aux gestes : le panneau et les réponses
	 * viennent des pages.
	 *
	 * @return array{string, array, Proof}
	 */
	private function createScreen(bool $hasVat, string $date = self::DATE_DECEMBER): array {

		$payer = (string)$this->createAssociateAccount()['class'];
		[$eProof] = $this->createProof($hasVat, date: $date);
		$proof = (string)$eProof['id'];

		$getInstructions = function(string $action, array $input, string $page = 'journal/operation'): array {
			$data = $this->getPageData($this->runPage($action, 'POST', $input, $page));
			return $this->renderScreen([], fn(): array => $this->getScreenAnswer($page, $action, (array)$data));
		};

		$getPayer = fn(string $paidBy): array => $getInstructions('selectPaidBy', ['proof' => $proof, 'index' => '0', 'paidBy' => $paidBy, 'associate' => ''], 'proof/writing');

		$fw = new \FailWatch();
		\journal\Pattern::fail('patternInactive', wrapper: 'patternChoice');

		$answers = [
			'payers' => ['other' => $payer, 'associate' => WritingLib::ASSOCIATE, 'employee' => WritingLib::EMPLOYEE_CLASS],
			'other' => $getPayer($payer),
			'associate' => $getPayer(WritingLib::ASSOCIATE),
			'employee' => $getPayer(WritingLib::EMPLOYEE_CLASS),
			'added2' => $getInstructions('addOperation', ['index' => '2']),
			'added3' => $getInstructions('addOperation', ['index' => '3']),
			'pattern' => $getInstructions('selectPattern', ['proof' => $proof, 'pattern' => '', 'patternNext' => '1', 'patternRemove' => '1']),
			'refused' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->js()->errors($fw)),
		];

		$input = ['proof' => $proof];
		$data = $this->getPageData($this->runPage('create', 'GET', $input));
		$view = $this->getView('journal/operation', 'create');

		$panel = $this->renderScreen($input, fn(): \Panel => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view)));

		return [$panel->dialogOpen.$panel->body.$panel->footer.$panel->dialogClose, $answers, $eProof];

	}

	private function getPageData(\Action $action): \stdClass {

		if($action instanceof \ViewAction === FALSE) {
			throw new \Exception('la page n\'affiche rien : '.$action::class);
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Une vue dessinée à l'adresse de sa page, dont les champs lisent la structure. */
	private function renderScreen(array $input, \Closure $render): \Panel|array {

		$getBefore = $_GET;
		$_GET = $input + ['structure' => (string)$this->eStructure['id']];

		try {
			return $render();
		} finally {
			$_GET = $getBefore;
		}

	}

	/**
	 * Les gestes de la saisie sous node. `getState()` rend la validité que le navigateur juge à l'envoi, champs cachés
	 * compris, les dates de la grille et la date commune ; `getSent()` ce que le formulaire enverrait.
	 */
	private function playPaidAt(string $screen, array $answers, string $scenario): array {

		$instructions = [];

		foreach(['function evalScope(', 'Lime.Instruction = '] as $head) {
			if($this->assertDecorPresent(preg_match('/^'.preg_quote($head, '/').'.*?^\}/ms', file_get_contents(LIME_DIRECTORY.'/framework/util/static/js/lime.js'), $matches) === 1, 'lime.js déclare '.$head)) {
				$instructions[] = $matches[0];
			}
		}

		$instructions[] = file_get_contents(LIME_DIRECTORY.'/accounting/journal/static/js/instruction.js');

		return $this->playScreen(
			[
				'framework/util/static/js/form.js', 'accounting/journal/static/js/operation.js', 'accounting/journal/static/js/pattern.js', 'accounting/journal/static/js/amount.js',
				'accounting/account/static/js/account.js', 'accounting/proof/static/js/writing.js',
			],
			['writing' => $screen],
			$answers,
			'
				'.json_encode($instructions).'.forEach(code => vm.runInContext(code, context));
				context.Lime.Tab = {select: () => {}};
				context.Lime.Alert.showStaticError = () => {};
				vm.runInContext("OperationAmount.checkAmounts = () => {}; OperationAmount.refreshBalance = () => {}; OperationAmount.fillRemainder = () => {};", context); // Les montants ne regardent pas ces cas

				Object.defineProperty(Element.prototype, "validity", {get: () => ({badInput: false})});
				Object.defineProperty(Element.prototype, "children", {get() { return new HTMLCollection(this.getElements()); }});
				Object.defineProperty(Element.prototype, "previousElementSibling", {get() {
					const elements = this.parentNode.getElements();
					return elements[elements.indexOf(this) - 1] ?? null;
				}});
				FORMS.push([/^:last-child/, node => node.parentNode.getElements().at(-1) === node]);

				// Un champ que personne n\'a rempli montre son attribut, que `Operation.copyDate()` écrit
				const typed = new Set();
				const {setAttribute} = Element.prototype;
				Element.prototype.setAttribute = function(name, value) {
					setAttribute.call(this, name, value);
					if(name === "value" && this.name.startsWith("paymentDate[") && typed.has(this) === false) {
						this.value = value;
					}
				};

				const all = selector => [...document.querySelectorAll(selector)];
				const paidAt = () => get(`[name="paidAt"]`);
				const getFields = () => all(`#operation-create-list [name^="date["]`);
				const getDates = () => getFields().map(field => field.value);

				// Les champs de date, cachés ou non, que le navigateur juge à l\'envoi
				const isValid = () => all(`form input[type="date"]`).every(({value, values: {min, max}}) =>
					value === "" || ((min === undefined || value >= min) && (max === undefined || value <= max))
				);

				const getPayments = () => [...new Set(all(`#operation-create-list [name^="paymentDate["]`).map(field => field.value))];
				const typePayment = value => { const field = get(`[name="paymentDate[1]"]`); typed.add(field); type(field, value); };

				const getState = () => [isValid(), [...new Set(getDates())], get(`[name="commonDate"]`).value];
				const getBounds = () => [...new Set(all(`[name="commonDate"], #operation-create-list [name^="date["], #operation-create-list [name^="paymentDate["]`).map(({values: {min, max}}) => (min ?? "") + "|" + (max ?? "")))].map(bounds => bounds.split("|"));
				const getSent = () => String(new URLSearchParams(new context.FormData(get("form"))));

				const reply = async json => { await answer(requests.length - 1, json); await wait(0); };
				const receive = async json => { run(get("#add-operation"), `new Ajax.Query(this).url("/").method("post").fetch()`); await reply(json); };

				const getPayer = name => get(`[name="paidBy"][value="${answers.payers[name]}"]`);
				const choosePayer = async name => { click(getPayer(name)); await reply(answers[name]); };
				const add = (index = 2) => receive(answers["added" + index]);
				const remove = () => run(all("[data-operation-delete] a").pop(), "Operation.deleteOperation(this)");

				const toggle = () => click(get("[data-common-toggle]"));
				const setCommon = isCommon => { if(get("[data-common-toggle]").checked !== isCommon) { toggle(); } };

				open(screens.writing);
				'.$scenario
		);

	}

	/** Ce que l'écran envoie, avec le compte de la charge et sa règle de TVA, que la personne choisit et que ces cas ne jouent pas. */
	private function getSentInput(string $sent): array {

		parse_str($sent, $input);

		$input['accountNumber'][1] = self::ACCOUNT_SERVICE;
		$input['accountLabel'][1] = \account\AccountLabelLib::pad(self::ACCOUNT_SERVICE);
		$input['vatRule'][1] = \journal\Operation::VAT_STD;

		return $input;

	}

	/** Les refus du serveur sur ce que l'écran envoie, avant qu'il écrive. */
	private function checkSent(Proof $eProof, string $sent): array {

		$input = $this->getSentInput($sent);

		return $this->getFailNames($this->checkInput($eProof, $input['paidBy'], $input));

	}

	/** Corriger le seul libellé de la facture déduisait sa TVA en juin, en plus de juillet. */
	public function testFlippedInvoiceRefusesNewDescription(): void {

		$cOperationInvoice = $this->checkFlippedInvoiceRefusesUpdate(1.0);

		if($cOperationInvoice->empty()) {
			return;
		}

		$action = $this->runPageRolledBack('doUpdate', 'POST', $this->getUpdateInput($cOperationInvoice));

		$this->assertEquals(['Operation::vatFlippedNotUpdatable'], $this->getActionFails($action), 'la page rend le refus');

	}

	public function testFlippedInvoiceRefusesNewAmount(): void {
		$this->checkFlippedInvoiceRefusesUpdate(2.0);
	}

	/** Rend la facture refusée, une collection vide quand le décor manque. */
	private function checkFlippedInvoiceRefusesUpdate(float $factor): \Collection {

		if($this->startFlip() === FALSE) {
			return new \Collection();
		}

		[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped();
		$hashes = [$cOperationInvoice->first()['hash'], $cOperationSettlement->first()['hash']];

		$this->assertEquals([0.0, $amount['vat']], $this->readDeducted(), 'contrôle du décor : la TVA est déduite en juillet, au paiement');

		$before = $this->readRows($hashes);

		// Sans la page, qui annule tout sur un refus : ce que le Lib a écrit avant de refuser se lirait ici
		$fw = new \FailWatch();
		$cOperation = \journal\OperationLib::prepareOperations($this->getStructureFull(), $this->getUpdateInput($cOperationInvoice, $factor), 'update', manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

		$this->assertEquals(['Operation::vatFlippedNotUpdatable'], $this->getFailNames($fw), 'la modification est refusée');
		$this->assertTrue($cOperation->empty(), 'aucune écriture n\'est rendue');
		$this->assertEquals($before, $this->readRows($hashes), 'la facture et son règlement n\'ont pas bougé, lettre comprise');
		$this->assertEquals([0.0, $amount['vat']], $this->readDeducted(), 'la TVA reste déduite une fois');

		return $cOperationInvoice;

	}

	/** Supprimer la facture seule puis la ressaisir déduisait deux fois la TVA en juillet. */
	public function testFlippedInvoiceRefusesDelete(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement, $amount, $eProof, $eThirdParty, $eAccountAssociate] = $this->createFlipped();
		$hashes = [$cOperationInvoice->first()['hash'], $cOperationSettlement->first()['hash']];
		$before = $this->readRows($hashes);

		$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'la suppression de la facture est refusée');
		$this->assertEquals($before, $this->readRows($hashes), 'rien n\'est effacé');

		// Le geste que le message donne : le règlement, puis la facture, puis la saisie
		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), 'le règlement se supprime');
		$this->assertEquals([0.0, 0.0], $this->readDeducted(), 'la TVA attend de nouveau');
		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'puis la facture');
		$this->assertEquals([], $this->readRows($hashes), 'il ne reste aucune ligne');

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, TRUE, self::DATE_OTHER), 'la facture se saisit de nouveau');
		$this->assertEquals([0.0, $amount['vat']], $this->readDeducted(), 'la TVA est déduite une fois, en juillet');

	}

	/** Le règlement supprimé, la facture se modifie, et sa TVA attend encore son paiement. */
	public function testInvoiceWithoutSettlementStaysPending(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped();
		$hash = $cOperationInvoice->first()['hash'];

		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), 'le règlement se supprime');
		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperationInvoice, 2.0))), 'la facture se modifie');

		$cOperationInvoice = $this->readGroup($hash);

		$this->assertEquals([[\journal\Operation::DEBIT, round($amount['vat'] * 2, 2)]], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), 'la TVA du nouveau montant attend au 44589');
		$this->assertEquals([], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'rien n\'est au 44566');
		$this->assertEquals([\account\AccountSetting::VAT_BUY_PENDING_CLASS], $this->readLine($cOperationInvoice, self::ACCOUNT_SERVICE, ['vatAccountNumber']), 'la charge désigne le 44589');
		$this->assertEquals([0.0, 0.0], $this->readDeducted(), 'rien n\'est déduit avant le paiement');

	}

	/**
	 * Une facture sans numéro payée dans l'exercice suivant n'est reliée à son règlement ni par une lettre ni par une
	 * pièce : elle se modifie, sans que sa TVA revienne au 44566.
	 */
	public function testUnlinkedSettlementNeverDeductsTwice(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$this->getFinancialYearNext();

		[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped(self::DATE_NEXT);
		$hash = $cOperationInvoice->first()['hash'];

		$this->assertEquals([[\journal\Operation::DEBIT, $amount['vat']]], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'contrôle du décor : le règlement de 2027 déduit la TVA');
		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperationInvoice))), 'la facture se modifie');

		$cOperationInvoice = $this->readGroup($hash);

		$this->assertEquals('Facture corrigée', $cOperationInvoice->first()['description'], 'le libellé est corrigé');
		$this->assertEquals([[\journal\Operation::DEBIT, $amount['vat']]], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), 'sa TVA reste au 44589');
		$this->assertEquals([], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'et ne revient pas au 44566');

	}

	/** Avec un numéro, le règlement de l'exercice suivant se retrouve par la pièce, sans lettre. */
	public function testSettlementNextYearFoundByDocument(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$this->getFinancialYearNext();

		[$cOperationInvoice] = $this->createFlipped(self::DATE_NEXT, number: TRUE);

		$this->assertEquals([NULL], $this->readLine($cOperationInvoice, self::SUPPLIER, ['lettering']), 'contrôle du décor : la facture n\'a pas de lettre');
		$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'la suppression est refusée');
		$this->readUpdateRefusal($this->getUpdateInput($cOperationInvoice));

	}

	/** Le libellé, la pièce et le tiers se corrigent depuis le livre-journal, et la facture reste protégée après eux. */
	public function testFlippedInvoiceKeepsQuickUpdate(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, , $amount] = $this->createFlipped();
		$eThirdPartyOther = $this->createThirdPartyByName('Autre fournisseur '.uniqid());

		foreach(['description' => 'Libellé corrigé', 'document' => 'FA-CORRIGEE', 'thirdParty' => (string)$eThirdPartyOther['id']] as $property => $value) {

			foreach($cOperationInvoice as $eOperation) {
				$action = $this->runPage('/@module/journal/Operation/doQuick', 'POST', ['id' => (string)$eOperation['id'], 'property' => $property, $property => $value]);
				$this->assertEquals([], $this->getActionFails($action), $property.' se corrige');
			}

		}

		$cOperationInvoice = $this->readGroup($cOperationInvoice->first()['hash']);

		$this->assertEquals([$eThirdPartyOther['id']], $this->readLine($cOperationInvoice, self::SUPPLIER, ['thirdParty']), 'le tiers est corrigé');
		$this->assertEquals([0.0, $amount['vat']], $this->readDeducted(), 'la TVA reste déduite une fois');
		$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'la lettre désigne encore le règlement, malgré le tiers et la pièce changés');

	}

	/**
	 * Le tiers changé pour tout un groupe retire sa lettre, donc le lien avec le règlement : refusé sur une facture dont
	 * la TVA a basculé, il passe sur la pièce, qui garde la lettre, et sur une facture que rien n'a fait basculer.
	 */
	public function testGroupUpdateKeepsTheLettering(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement] = $this->createFlipped(number: TRUE);
		$hashes = [$cOperationInvoice->first()['hash'], $cOperationSettlement->first()['hash']];
		$before = $this->readRows($hashes);

		$this->assertEquals(['Operation::thirdPartyVatFlipped'], $this->getActionFails($this->updateGroup($cOperationInvoice, ['thirdParty', 'document'])), 'le tiers du groupe est refusé');
		$this->assertEquals($before, $this->readRows($hashes), 'rien n\'a changé, lettre comprise');

		$this->assertEquals([], $this->getActionFails($this->updateGroup($cOperationInvoice, ['document'])), 'la pièce du groupe se corrige');
		$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'la lettre retient encore la facture');

		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), 'le règlement se supprime');
		$this->assertEquals([], $this->getActionFails($this->updateGroup($cOperationInvoice, ['thirdParty', 'document'])), 'sans bascule, le tiers du groupe se corrige');

	}

	/**
	 * Sans lettre, la pièce et le tiers modifiés coupent le lien avec le règlement de l'exercice suivant : la facture se
	 * modifie, et sa TVA attend encore au 44589 au lieu de revenir au 44566 en plus de la bascule.
	 */
	public function testUnletteredInvoiceNeverDeductsTwiceAfterGroupUpdate(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$this->getFinancialYearNext();

		[$cOperationInvoice, , $amount] = $this->createFlipped(self::DATE_NEXT, number: TRUE);
		$hash = $cOperationInvoice->first()['hash'];

		$this->assertEquals($amount['vat'], \vat\PendingLib::getFlipped($hash), 'contrôle du décor : la pièce désigne le règlement');

		$this->assertEquals([], $this->getActionFails($this->updateGroup($cOperationInvoice, ['thirdParty', 'document'])), 'le tiers et la pièce se corrigent');
		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($this->readGroup($hash)))), 'la facture se modifie');

		$cOperationInvoice = $this->readGroup($hash);

		$this->assertEquals('FA-CORRIGEE', $cOperationInvoice->first()['document'], 'la pièce reste corrigée');
		$this->assertEquals([[\journal\Operation::DEBIT, $amount['vat']]], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), 'sa TVA reste au 44589');
		$this->assertEquals([], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), 'et ne revient pas au 44566');

	}

	/** Le règlement se corrige sans la facture : seule la facture est retenue. */
	public function testSettlementStaysUpdatable(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped();
		$lettering = $this->readLine($cOperationInvoice, self::SUPPLIER, ['lettering']);

		foreach([self::DATE_OTHER, '2026-07-25'] as $date) {

			$input = $this->getUpdateInput($cOperationSettlement);
			$input['date'] = array_fill_keys(array_keys($input['date']), $date);

			$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $input)), 'le libellé puis la date du règlement se modifient');

			foreach([$cOperationInvoice, $cOperationSettlement] as $cOperation) {

				$eOperation = \journal\Operation::model()->select('lettering', 'letteredAt')->whereHash($cOperation->first()['hash'])->where('accountLabel LIKE "401%"')->get();
				$this->assertEquals([...$lettering, $date], [$eOperation['lettering'], $eOperation['letteredAt']], 'la lettre reste, à la date du règlement');

			}

			$this->assertEquals($amount['vat'], $this->readFlipped($cOperationInvoice), 'la bascule se lit toujours');
			$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), 'la facture ne se supprime pas');
			$this->assertEquals([0.0, $amount['vat']], $this->readDeducted(), 'la TVA reste déduite une fois');

		}

	}

	/** Le montant payé changé, l'ancienne lettre ne constate plus rien : elle part des deux côtés. */
	public function testSettlementAmountDropsTheLetter(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement] = $this->createFlipped();
		$hashes = [$cOperationInvoice->first()['hash'], $cOperationSettlement->first()['hash']];
		$readLettering = fn(): array => array_map(fn(string $hash) => $this->readLine($this->readGroup($hash), self::SUPPLIER, ['lettering']), $hashes);

		$this->assertTrue($readLettering()[0] !== [NULL], 'contrôle du décor : une lettre les réunit');
		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperationSettlement, 0.5))), 'le montant du règlement se modifie');
		$this->assertEquals([[NULL], [NULL]], $readLettering(), 'la lettre part');

	}

	/** Le 401 remplacé par la banque ou l'associé : la facture est payée, sa TVA se déduit à sa date. */
	public function testInvoiceTurnedIntoPaymentDeductsItsVat(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		foreach(['512', self::ACCOUNT_ASSOCIATE] as $class) {

			[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped();
			$hash = $cOperationInvoice->first()['hash'];
			$before = $this->readDeducted()[0];

			$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), $class.' : le règlement se supprime');

			$input = $this->getUpdateInput($cOperationInvoice);
			$index = array_search(self::SUPPLIER, $input['accountNumber']);
			$input['accountNumber'][$index] = ($class === '512') ? $class : (string)$this->readLine($cOperationSettlement, $class, ['accountNumber'])[0];
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($input['accountNumber'][$index]);

			$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $input)), $class.' : la facture se modifie');

			$cOperationInvoice = $this->readGroup($hash);

			$this->assertEquals([[], []], [$this->getLines($cOperationInvoice, self::SUPPLIER), $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS)], $class.' : plus rien n\'est dû, rien n\'attend');
			$this->assertEquals([[\journal\Operation::DEBIT, $amount['vat']]], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $class.' : la TVA est au 44566');
			$this->assertEquals(round($before + $amount['vat'], 2), $this->readDeducted()[0], $class.' : elle se déduit en juin');

		}

	}

	/** La prestation saisie dont la charge devient un bien : un bien se déduit à la facture, sa TVA n'attend plus. */
	public function testServiceTurnedIntoGoodDeductsItsVat(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice, $cOperationSettlement, $amount] = $this->createFlipped();

		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), 'le règlement se supprime');

		$input = $this->getUpdateInput($cOperationInvoice);
		$index = array_search(self::ACCOUNT_SERVICE, $input['accountNumber']);
		$input['accountNumber'][$index] = self::ACCOUNT_GOODS;
		$input['accountLabel'][$index] = \account\AccountLabelLib::pad(self::ACCOUNT_GOODS);

		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $input)), 'la facture se modifie');

		$cOperationInvoice = $this->readGroup($cOperationInvoice->first()['hash']);

		$this->assertEquals([[], [[\journal\Operation::DEBIT, $amount['vat']]]], [$this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT)], 'sa TVA est au 44566, plus au 44589');

	}

	/**
	 * Un achat repris d'un FEC, sa TVA au 44586 liée à sa charge (`\financialYear\ImportLib`) : modifié avant son
	 * règlement, il garde l'attente à ce compte, qu'il soit dû au 401 ou au 408 d'une facture non parvenue.
	 */
	public function testLinkedVatToPayStaysPending(): void {

		if($this->startFlip() === FALSE or $this->requireAccount(\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS) === FALSE) {
			return;
		}

		foreach([
			[self::ACCOUNT_GOODS, self::SUPPLIER, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS],
			[self::ACCOUNT_SERVICE, self::SUPPLIER, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS],
			[self::ACCOUNT_GOODS, \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_TO_PAY_CLASS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS],
			[self::ACCOUNT_GOODS, '512', \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT],
		] as [$charge, $counterpart, $classExpected]) {

			$label = $charge.' contre '.$counterpart;

			$cOperation = $this->createByHand(self::DATE_PROOF, $this->createThirdPartyByName('Fournisseur repris '.uniqid()), NULL, [
				[$charge, \journal\Operation::DEBIT, 100.0],
				[\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \journal\Operation::DEBIT, 20.0],
				[self::SUPPLIER, \journal\Operation::CREDIT, 120.0],
			]);
			$hash = $cOperation->first()['hash'];

			// Sans build() : le lien et la règle que l'import d'un FEC pose, sans passer par un fichier
			\journal\Operation::model()->whereHash($hash)->where('accountLabel LIKE "44586%"')->update(['operation' => $cOperation->first()]);
			\journal\Operation::model()->whereHash($hash)->where('accountLabel LIKE "'.$charge.'%"')->update(['vatAccountNumber' => \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, 'vatRate' => 20.0, 'vatRule' => \journal\Operation::VAT_STD_DEDUCTIBLE]);

			$input = $this->getUpdateInput($this->readGroup($hash));
			$index = array_search(self::SUPPLIER, $input['accountNumber']);
			$input['accountNumber'][$index] = $counterpart;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($counterpart);

			$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $input)), $label.' : l\'achat se modifie');

			$cOperation = $this->readGroup($hash);

			$this->assertEquals([$classExpected => [[\journal\Operation::DEBIT, 20.0]]], array_filter([
				\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS => $this->getLines($cOperation, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS),
				\account\AccountSetting::VAT_BUY_PENDING_CLASS => $this->getLines($cOperation, \account\AccountSetting::VAT_BUY_PENDING_CLASS),
				\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT => $this->getLines($cOperation, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT),
			]), $label.' : sa TVA est au '.$classExpected);
			$this->assertEquals([$classExpected], $this->readLine($cOperation, $charge, ['vatAccountNumber']), $label.' : la charge désigne ce compte');

		}

	}

	/** Deux factures et le règlement de la première sous une même lettre : seule la première est retenue. */
	public function testSharedLetterKeepsTheOtherInvoice(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur de deux factures '.uniqid());

		$cOperationPaid = $this->createWaiting($eThirdParty, 'FA-PAYEE', 100.0);
		$cOperationDue = $this->createWaiting($eThirdParty, 'FA-DUE', 200.0);
		$cOperationSettlement = $this->createSettlement($eThirdParty, 'FA-PAYEE', 100.0);

		$this->letter([$cOperationPaid, $cOperationDue, $cOperationSettlement]);

		$this->assertEquals([20.0, 0.0], [$this->readFlipped($cOperationPaid), $this->readFlipped($cOperationDue)], 'la bascule est celle de la facture payée');

		$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationPaid)), 'la facture payée ne se supprime pas');
		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationDue)), 'la facture due se supprime');
		$this->assertEquals(20.0, $this->readFlipped($cOperationPaid), 'la lettre partie avec elle, la pièce retient encore la facture payée');

	}

	/** Deux factures réglées ensemble sous la pièce de la première : la bascule dépasse la TVA de celle-ci, le reste est à l'autre. */
	public function testSettlementOfTwoInvoicesKeepsBoth(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur réglé en une fois '.uniqid());

		$cOperationFirst = $this->createWaiting($eThirdParty, 'FA-1', 100.0);
		$cOperationSecond = $this->createWaiting($eThirdParty, 'FA-2', 200.0);
		$cOperationSettlement = $this->createSettlement($eThirdParty, 'FA-1', 300.0);

		$this->letter([$cOperationFirst, $cOperationSecond, $cOperationSettlement]);

		$this->assertEquals([60.0, 40.0], [$this->readFlipped($cOperationFirst), $this->readFlipped($cOperationSecond)], 'la seconde retrouve la part de la bascule qui dépasse la TVA de la première');

		foreach(['première' => $cOperationFirst, 'seconde' => $cOperationSecond] as $label => $cOperation) {
			$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperation)), 'la '.$label.' ne se supprime pas');
		}

	}

	/** Le compte fournisseur de la première facture tient sur deux lignes, un acompte et un solde : sa TVA ne se retranche qu'une fois. */
	public function testSplitSupplierLineIsReadOnce(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur sur deux lignes '.uniqid());

		$cOperationFirst = $this->createByHand(self::DATE_PROOF, $eThirdParty, 'FA-1', [
			[self::ACCOUNT_SERVICE, \journal\Operation::DEBIT, 100.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, 20.0],
			[self::SUPPLIER, \journal\Operation::CREDIT, 50.0],
			[self::SUPPLIER, \journal\Operation::CREDIT, 70.0],
		]);
		$cOperationSecond = $this->createWaiting($eThirdParty, 'FA-2', 200.0);

		$this->letter([$cOperationFirst, $cOperationSecond, $this->createSettlement($eThirdParty, 'FA-1', 300.0)]);

		$this->assertEquals(2, \journal\Operation::model()->whereHash($cOperationFirst->first()['hash'])->whereLettering('!=', NULL)->count(), 'contrôle du décor : les deux lignes sont lettrées');
		$this->assertEquals(40.0, $this->readFlipped($cOperationSecond), 'la seconde garde toute la part qui lui revient');

	}

	/** Deux factures du même tiers sous le même numéro : le règlement désigne l'une et l'autre, aucune n'est libérée. */
	public function testSharedLetterKeepsInvoicesOfTheSameDocument(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur au numéro en double '.uniqid());

		$cOperationFirst = $this->createWaiting($eThirdParty, 'FA-DOUBLE', 100.0);
		$cOperationSecond = $this->createWaiting($eThirdParty, 'FA-DOUBLE', 100.0);

		$this->letter([$cOperationFirst, $cOperationSecond, $this->createSettlement($eThirdParty, 'FA-DOUBLE', 200.0)]);

		$this->assertEquals([40.0, 40.0], [$this->readFlipped($cOperationFirst), $this->readFlipped($cOperationSecond)], 'la bascule compte pour les deux');

	}

	/** La pièce de la facture payée corrigée après coup : aucune autre facture ne porte l'ancienne, la lettre retient encore la facture. */
	public function testSharedLetterKeepsTheCorrectedInvoice(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur de deux factures '.uniqid());

		$cOperationPaid = $this->createWaiting($eThirdParty, 'FA-PAYEE', 100.0);
		$this->letter([$cOperationPaid, $this->createWaiting($eThirdParty, 'FA-DUE', 200.0), $this->createSettlement($eThirdParty, 'FA-PAYEE', 100.0)]);

		$this->assertEquals([], $this->getActionFails($this->updateGroup($cOperationPaid, ['document'])), 'la pièce se corrige');
		$this->assertEquals(20.0, $this->readFlipped($cOperationPaid), 'la bascule est encore la sienne');

	}

	/** Les lettres repartent de AA à chaque exercice : le règlement d'une autre facture, lettré pareil l'année suivante, ne retient rien. */
	public function testSameLetterOfAnotherYearIsIgnored(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur sur deux exercices '.uniqid());

		$cOperationDue = $this->createWaiting($eThirdParty, NULL, 100.0);
		$cOperationSettlement = $this->createSettlement($eThirdParty, NULL, 100.0);

		// Sans LetteringLib : les deux exercices sont lettrés chacun de son côté, à la même lettre
		foreach([[$cOperationDue, $this->getFinancialYear()], [$cOperationSettlement, $this->getFinancialYearNext()]] as [$cOperation, $eFinancialYear]) {
			\journal\Operation::model()->whereHash($cOperation->first()['hash'])->where('accountLabel LIKE "401%"')->update(['lettering' => 'ZZQ', 'letteredAt' => self::DATE_OTHER, 'financialYear' => $eFinancialYear]);
		}

		$this->assertEquals(0.0, $this->readFlipped($cOperationDue), 'la lettre ne vaut que dans son exercice');

		\journal\Operation::model()->whereHash($cOperationSettlement->first()['hash'])->update(['financialYear' => $this->getFinancialYear()]);

		$this->assertEquals(20.0, $this->readFlipped($cOperationDue), 'contrôle du décor : dans le même exercice, elle désigne le règlement');

	}

	/** Une bascule sous une règle de TVA que la déclaration ne lit pas n'a rien déduit : elle ne retient pas la facture. */
	public function testFlipWithoutDeductibleRuleIsIgnored(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur sans règle '.uniqid());

		$cOperationInvoice = $this->createWaiting($eThirdParty, 'FA-REGLE', 100.0);
		$cOperationSettlement = $this->createSettlement($eThirdParty, 'FA-REGLE', 100.0);

		$this->assertEquals(20.0, $this->readFlipped($cOperationInvoice), 'contrôle du décor : la bascule est lue');

		\journal\Operation::model()->whereHash($cOperationSettlement->first()['hash'])->where('accountLabel LIKE "44566%"')->update(['vatRule' => \journal\Operation::VAT_HC]);

		$this->assertEquals(0.0, $this->readFlipped($cOperationInvoice), 'hors champ, elle n\'est pas déclarée et ne retient rien');

	}

	/** Le message propose de corriger la pièce et le tiers d'une facture lettrée seulement, et nomme la facture d'une sélection. */
	public function testRefusalsNameThePossibleGesture(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur des messages '.uniqid());

		foreach([['FA-MESSAGE', 'la facture FA-MESSAGE avec'], [NULL, 'la facture « Saisie à la main » du 10/06/2026 avec']] as [$document, $name]) {

			$cOperationInvoice = $this->createWaiting($eThirdParty, $document, 100.0);
			$cOperationSettlement = $this->createSettlement($eThirdParty, $document, 100.0);
			$input = $this->getUpdateInput($cOperationInvoice);

			if($document !== NULL) {
				$message = $this->readUpdateRefusal($input);
				$this->assertEquals([TRUE, FALSE], [str_contains($message, 'corriger son libellé ligne par ligne'), str_contains($message, 'tiers')], 'sans lettre, seul le libellé est proposé : '.$message);
			}

			$this->letter([$cOperationInvoice, $cOperationSettlement]);

			$this->assertTrue(str_contains($this->readUpdateRefusal($input), 'corriger son libellé, sa pièce et son tiers ligne par ligne'), 'lettrée, la pièce et le tiers aussi');

			$action = $this->updateGroup($cOperationInvoice, ['thirdParty']);
			$this->assertEquals(['Operation::thirdPartyVatFlipped'], $this->getActionFails($action), 'le tiers du groupe est refusé');
			$this->assertTrue(str_contains($this->readMessage(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)), $name), 'le message nomme la facture : '.$name);

		}

	}

	/** Lettrée avec un avoir et réglée sans lettre, la facture n'est reliée à son règlement que par sa pièce : le message ne propose pas de la corriger. */
	public function testLetterOfACreditNoteIsNotTheSettlement(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur avec avoir '.uniqid());

		$cOperationInvoice = $this->createWaiting($eThirdParty, 'FA-AVOIR', 100.0);
		$cOperationCredit = $this->createByHand(self::DATE_PROOF, $eThirdParty, 'AV-1', [
			[self::ACCOUNT_SERVICE, \journal\Operation::CREDIT, 100.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::CREDIT, 20.0],
			[self::SUPPLIER, \journal\Operation::DEBIT, 120.0],
		]);

		$this->letter([$cOperationInvoice, $cOperationCredit]);
		$this->createSettlement($eThirdParty, 'FA-AVOIR', 100.0);

		$message = $this->readUpdateRefusal($this->getUpdateInput($cOperationInvoice));

		$this->assertEquals([TRUE, FALSE], [str_contains($message, 'corriger son libellé ligne par ligne'), str_contains($message, 'tiers')], 'seul le libellé est proposé : '.$message);

	}

	/** Payée, rejetée, repayée : la facture est retenue tant qu'une bascule n'est pas défaite, ni un avoir ni une autre facture ne comptant pour un rejet. */
	public function testRejectedSettlementReopensTheInvoice(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du rejet '.uniqid());

		$cOperationInvoice = $this->createWaiting($eThirdParty, 'FA-REJET', 100.0);
		$cOperationSettlement = $this->createSettlement($eThirdParty, 'FA-REJET', 100.0);
		// Un avoir et une autre facture à la même pièce
		$cOperationCreditNote = $this->createByHand(self::DATE_OTHER, $eThirdParty, 'FA-REJET', [
			[self::SUPPLIER, \journal\Operation::DEBIT, 60.0],
			[self::ACCOUNT_SERVICE, \journal\Operation::CREDIT, 50.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::CREDIT, 10.0],
		]);
		$cOperationOther = $this->createWaiting($eThirdParty, 'FA-REJET', 50.0);

		$this->assertEquals(20.0, $this->readFlipped($cOperationInvoice), 'payée : la bascule est entière');
		$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationCreditNote)), 'l\'avoir se supprime');

		$cOperationReject = $this->createReject($eThirdParty, 'FA-REJET', 100.0);

		$this->assertEquals([0.0, 0.0, 0.0], array_map($this->readFlipped(...), [$cOperationInvoice, $cOperationSettlement, $cOperationReject]), 'rejetée : rien n\'est retenu');
		$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperationInvoice))), 'la facture se modifie');

		$this->createSettlement($eThirdParty, 'FA-REJET', 100.0);

		$this->assertEquals(20.0, $this->readFlipped($cOperationInvoice), 'repayée : la bascule compte de nouveau');

	}

	private function createReject(\thirdParty\ThirdParty $eThirdParty, ?string $document, float $amount): \Collection {

		return $this->createByHand(self::DATE_OTHER, $eThirdParty, $document, [
			['512', \journal\Operation::DEBIT, $amount * 1.2],
			[self::SUPPLIER, \journal\Operation::CREDIT, $amount * 1.2],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, $amount * 0.2],
			[\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, \journal\Operation::CREDIT, $amount * 0.2],
		]);

	}

	/** Un groupe refait sous un autre hash (deleteByHash() avec $newHash) n'est pas une suppression. */
	public function testReplacedGroupIsNotRefused(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		[$cOperationInvoice] = $this->createFlipped();
		$hash = $cOperationInvoice->first()['hash'];

		\journal\OperationLib::deleteByHash($hash, \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));

		$this->assertTrue($this->readGroup($hash)->empty(), 'le groupe laisse la place à celui qui le remplace');

	}

	/**
	 * Un achat saisi à la main, sa TVA au 44586 ou au 44589 sur une ligne à elle, puis réglé avec sa bascule :
	 * supprimé et ressaisi, il déduirait deux fois. Avant le règlement, rien ne le retient.
	 */
	public function testHandWrittenWaitingAccounts(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		foreach([\account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS, \account\AccountSetting::VAT_BUY_PENDING_CLASS] as $class) {

			if($this->requireAccount($class) === FALSE) {
				return;
			}

			$eThirdParty = $this->createThirdPartyByName('Fournisseur à la main '.uniqid());
			$document = 'MAIN-'.$class;

			$cOperationInvoice = $this->createByHand(self::DATE_PROOF, $eThirdParty, $document, [
				[self::ACCOUNT_GOODS, \journal\Operation::DEBIT, 100.0],
				[$class, \journal\Operation::DEBIT, 20.0],
				[self::SUPPLIER, \journal\Operation::CREDIT, 120.0],
			]);

			$this->assertEquals(0.0, \vat\PendingLib::getFlipped($cOperationInvoice->first()['hash']), $class.' : non réglé, rien n\'a basculé');
			$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperationInvoice))), $class.' : non réglé, l\'achat se modifie');

			$cOperationSettlement = $this->createByHand(self::DATE_OTHER, $eThirdParty, $document, [
				[self::SUPPLIER, \journal\Operation::DEBIT, 120.0],
				['512', \journal\Operation::CREDIT, 120.0],
				[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT, 20.0],
				[$class, \journal\Operation::CREDIT, 20.0],
			]);

			$this->assertEquals([20.0, 0.0], [\vat\PendingLib::getFlipped($cOperationInvoice->first()['hash']), \vat\PendingLib::getFlipped($cOperationSettlement->first()['hash'])], $class.' : la TVA de l\'achat a basculé, le règlement n\'est pas une facture');
			$this->assertEquals(['Operation::deleteVatFlipped'], $this->getActionFails($this->deleteGroup($cOperationInvoice)), $class.' : réglé, l\'achat ne se supprime plus');

			$cOperationReject = $this->createByHand(self::DATE_OTHER, $eThirdParty, $document, [
				['512', \journal\Operation::DEBIT, 120.0],
				[self::SUPPLIER, \journal\Operation::CREDIT, 120.0],
				[$class, \journal\Operation::DEBIT, 20.0],
				[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::CREDIT, 20.0],
			]);

			$this->assertEquals([0.0, 0.0], [\vat\PendingLib::getFlipped($cOperationSettlement->first()['hash']), \vat\PendingLib::getFlipped($cOperationReject->first()['hash'])], $class.' : un règlement et son rejet ne se retiennent pas l\'un l\'autre');
			$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationReject)), $class.' : le rejet se supprime');
			$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationSettlement)), $class.' : son règlement se supprime');
			$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperationInvoice)), $class.' : puis l\'achat');

		}

	}

	/** L'écriture de la clôture, seule à constater un achat au 44586 d'office, ne se modifie ni ne se supprime au journal, réglée ou non. */
	public function testClosingEntryIsAlreadyClosed(): void {

		if($this->startFlip() === FALSE) {
			return;
		}

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);
		$eOperation = \journal\OperationLib::getByHash($this->createFlipped()[0]->first()['hash'])->first();

		$this->assertEquals([TRUE, TRUE], [$eOperation->acceptUpdateLine(), $eOperation->acceptDelete()], 'contrôle du décor : la même ligne, saisie, est ouverte');

		$eOperation['hash'] = $hash;

		$this->assertEquals(['closing', FALSE, FALSE, FALSE], [$eOperation->getWriteRefusal(), $eOperation->acceptUpdateLine(), $eOperation->acceptUpdateQuick(), $eOperation->acceptDelete()], 'écrite par la clôture, elle ne l\'est plus');

	}

	/** Dans chaque régime, une facture que rien n'a fait basculer se modifie puis se supprime comme avant. */
	public function testEachRegimeKeepsOtherInvoices(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$accountingTypes = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS)
				? [\financialYear\FinancialYear::CASH]
				: [\financialYear\FinancialYear::ACCRUAL, \financialYear\FinancialYear::CASH];

			foreach($accountingTypes as $accountingType) {

				$this->setRegime($accountingMode, $accountingType, $hasVat);
				$regime = $accountingMode.', '.$accountingType.($hasVat ? ', assujettie' : ', non assujettie');

				if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
					$groups = ['dépense' => [$this->createByHand(self::DATE_PROOF, new \thirdParty\ThirdParty(), NULL, [[self::ACCOUNT_GOODS, \journal\Operation::DEBIT, 100.0]])]];
				} else {

					$groups = [];

					foreach([
						'bien payé un autre jour' => [self::ACCOUNT_GOODS, self::DATE_OTHER],
						'prestation payée le jour même' => [self::ACCOUNT_SERVICE, self::DATE_PROOF],
					] + (($hasVat and $accountingType === \financialYear\FinancialYear::ACCRUAL) ? [] : [
						'prestation payée un autre jour' => [self::ACCOUNT_SERVICE, self::DATE_OTHER],
					]) as $label => [$charge, $paidAt]) {

						[$eProof, $eThirdParty] = $this->createProof($hasVat, number: TRUE);
						$eAccountAssociate = $this->createAssociateAccount();

						$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], $charge, $hasVat, $paidAt), $regime.', '.$label.' : la saisie passe');
						$groups[$label] = [$this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash'])];

					}

				}

				foreach($groups as $label => [$cOperation]) {

					$hash = $cOperation->first()['hash'];
					$lines = $this->readAmounts($cOperation);

					$this->assertEquals(0.0, \vat\PendingLib::getFlipped($hash), $regime.', '.$label.' : rien n\'a basculé');
					$this->assertEquals([], $this->getActionFails($this->runPage('doUpdate', 'POST', $this->getUpdateInput($cOperation))), $regime.', '.$label.' : elle se modifie');

					$cOperation = $this->readGroup($hash);
					$this->assertEquals($lines, $this->readAmounts($cOperation), $regime.', '.$label.' : ses comptes et ses montants restent');
					$this->assertEquals([], $this->getActionFails($this->deleteGroup($cOperation)), $regime.', '.$label.' : elle se supprime');
					$this->assertTrue($this->readGroup($hash)->empty(), $regime.', '.$label.' : il n\'en reste rien');

				}

			}

		});

	}

	/** Une société à l'engagement et assujettie : le seul régime où la TVA d'un achat attend son paiement. */
	private function startFlip(): bool {

		if($this->requireDecor() === FALSE) {
			return FALSE;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		return TRUE;

	}

	/** Une prestation payée par l'associé un autre jour, saisie par la page : sa facture et le règlement qui a basculé sa TVA. */
	private function createFlipped(string $paidAt = self::DATE_OTHER, bool $number = FALSE): array {

		[$eProof, $eThirdParty, $amount] = $this->createProof(TRUE, number: $number);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, TRUE, $paidAt), 'contrôle du décor : la saisie passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals([[\journal\Operation::DEBIT, $amount['vat']]], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), 'contrôle du décor : la TVA de la facture est au 44589');

		return [$cOperationInvoice, $cOperationSettlement, $amount, $eProof, $eThirdParty, $eAccountAssociate];

	}

	/** Une écriture saisie au livre-journal par la page, sans TVA calculée. Les lignes : le compte, le sens, le montant. */
	private function createByHand(string $date, \thirdParty\ThirdParty $eThirdParty, ?string $document, array $lines): \Collection {

		$input = [
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)\journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
		];

		foreach($lines as $index => [$account, $type, $amount]) {

			foreach([
				'date' => $date, 'accountNumber' => $account, 'accountLabel' => \account\AccountLabelLib::pad($account),
				'description' => 'Saisie à la main', 'document' => (string)$document, 'thirdParty' => $eThirdParty->empty() ? '' : (string)$eThirdParty['id'],
				'type' => $type, 'amount' => (string)$amount,
				'vatRate' => '0', 'vatValue' => '0', 'vatRule' => \account\AccountLabelLib::isFromClasses($account, [\account\AccountSetting::VAT_BUY_CLASS_PREFIX, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS]) ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_HC,
			] as $property => $value) {
				$input[$property][$index] = $value;
			}

		}

		$idBefore = \journal\Operation::model()->select(['max' => new \Sql('MAX(id)', 'int')])->get()['max'] ?? 0;

		$this->assertEquals([], $this->getActionFails($this->runPage('doCreate', 'POST', $input)), 'contrôle du décor : l\'écriture se saisit');

		return $this->readGroup(\journal\Operation::model()->select('hash')->whereId('>', $idBefore)->get()['hash']);

	}

	/** Une prestation due au fournisseur, sa TVA au 44589. */
	private function createWaiting(\thirdParty\ThirdParty $eThirdParty, ?string $document, float $amount): \Collection {

		return $this->createByHand(self::DATE_PROOF, $eThirdParty, $document, [
			[self::ACCOUNT_SERVICE, \journal\Operation::DEBIT, $amount],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::DEBIT, $amount * 0.2],
			[self::SUPPLIER, \journal\Operation::CREDIT, $amount * 1.2],
		]);

	}

	/** Le règlement d'une prestation, avec la bascule de sa TVA. */
	private function createSettlement(\thirdParty\ThirdParty $eThirdParty, ?string $document, float $amount): \Collection {

		return $this->createByHand(self::DATE_OTHER, $eThirdParty, $document, [
			[self::SUPPLIER, \journal\Operation::DEBIT, $amount * 1.2],
			['512', \journal\Operation::CREDIT, $amount * 1.2],
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, \journal\Operation::DEBIT, $amount * 0.2],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, \journal\Operation::CREDIT, $amount * 0.2],
		]);

	}

	private function letter(array $groups): void {

		$hashes = array_map(fn(\Collection $cOperation) => $cOperation->first()['hash'], $groups);

		$this->assertEquals(1, count(\journal\LetteringLib::letterSettled($this->getFinancialYear(), $hashes)), 'contrôle du décor : une lettre réunit les écritures');

	}

	private function readFlipped(\Collection $cOperation): float {
		return \vat\PendingLib::getFlipped($cOperation->first()['hash']);
	}

	/** Le premier refus tel que l'écran l'affiche. */
	private function readMessage(\FailWatch $fw): string {

		[$package, $failName, $arguments] = first($fw->get());

		return $fw->getMessage($package, $failName, $arguments);

	}

	/** Le message que rend la modification refusée, sans la page. */
	private function readUpdateRefusal(array $input): string {

		$fw = new \FailWatch();

		\journal\OperationLib::prepareOperations($this->getStructureFull(), $input, 'update', manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

		$this->assertEquals(['Operation::vatFlippedNotUpdatable'], $this->getFailNames($fw), 'la modification est refusée');

		return $this->readMessage($fw);

	}

	/** Ce que poste l'écran de modification : les lignes que la structure a saisies, la TVA portée par sa charge. */
	private function getUpdateInput(\Collection $cOperation, float $factor = 1.0): array {

		$input = [
			'hash' => $cOperation->first()['hash'],
			'financialYear' => (string)$cOperation->first()['financialYear']['id'],
			'journalCode' => $cOperation->first()['journalCode']->empty() ? '' : (string)\journal\JournalCodeLib::askByCode($cOperation->first()['journalCode']['code'])['id'],
			'cashflow' => '',
		];

		$index = 0;

		foreach($cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['operation']->empty()) as $eOperation) {

			$eOperationVat = $cOperation->find(fn(\journal\Operation $e) => $e['operation']->is($eOperation))->first();

			foreach([
				'id' => (string)$eOperation['id'], 'date' => $eOperation['date'], 'accountNumber' => $eOperation['accountNumber'], 'accountLabel' => $eOperation['accountLabel'],
				'description' => 'Facture corrigée', 'document' => (string)$eOperation['document'], 'thirdParty' => $eOperation['thirdParty']->empty() ? '' : (string)$eOperation['thirdParty']['id'],
				'type' => $eOperation['type'], 'amount' => (string)round($eOperation['amount'] * $factor, 2), 'vatRate' => (string)$eOperation['vatRate'],
				'vatValue' => (string)round(($eOperationVat['amount'] ?? 0.0) * $factor, 2), 'vatRule' => $eOperation['vatRule'],
			] as $property => $value) {
				$input[$property][$index] = $value;
			}

			$index++;

		}

		return $input;

	}

	/** La modification par lot du livre-journal : un autre tiers, une autre pièce, sur le groupe entier. */
	private function updateGroup(\Collection $cOperation, array $properties): \Action {

		return $this->runPage('doUpdateProperty', 'POST', [
			'ids' => [(string)$cOperation->first()['id']],
			'property' => $properties,
			'thirdParty' => (string)$this->createThirdPartyByName('Autre fournisseur '.uniqid())['id'],
			'document' => 'FA-CORRIGEE',
		]);

	}

	private function deleteGroup(\Collection $cOperation): \Action {
		return $this->runPage('doDelete', 'POST', ['id' => (string)$cOperation->first()['id'], 'origin' => 'operation']);
	}

	private function getActionFails(\Action $action): array {
		return ($action instanceof \FailAction) ? $this->getFailNames(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action)) : [];
	}

	/** La TVA déductible que la déclaration compte en juin, mois de la facture, et en juillet, mois du paiement. */
	private function readDeducted(): array {

		$deducted = [];

		foreach([['2026-06-01', '2026-06-30'], ['2026-07-01', '2026-07-31']] as [$from, $to]) {

			$check = \vat\VatLib::getForCheck($this->getStructureFull(), new \Search(['financialYear' => $this->getFinancialYear(), 'minDate' => $from, 'vatPendingFrom' => $from, 'maxDate' => $to]));

			$deducted[] = round(array_sum(array_column($check['taxes'][\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT] ?? [], 'amount')), 2);

		}

		return $deducted;

	}

	/** Les lignes des groupes telles qu'elles sont en base. */
	private function readRows(array $hashes): array {

		$rows = [];

		foreach($hashes as $hash) {
			foreach($this->readGroup($hash) as $eOperation) {
				$rows[] = [$eOperation['id'], $eOperation['date'], $eOperation['accountLabel'], $eOperation['type'], (float)$eOperation['amount'], $eOperation['lettering'], $eOperation['description'], $eOperation['vatAccountNumber']];
			}
		}

		return $rows;

	}

	private function readAmounts(\Collection $cOperation): array {

		$amounts = array_values($cOperation->makeArray(fn(\journal\Operation $eOperation) => $eOperation['accountLabel'].' '.$eOperation['type'].' '.(float)$eOperation['amount']));
		sort($amounts);

		return $amounts;

	}

	/** Le même jour : la facture au 401, le règlement du 401 au compte courant, lettrés ; rien n'attend. */
	private function checkAccrualSameDay(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat, number: TRUE);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_PROOF), $regime.' : payée le jour de la pièce, la saisie passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals([self::DATE_PROOF, \journal\Operation::CREDIT, $amount['ttc']], $this->readLine($cOperationInvoice, self::SUPPLIER, ['date', 'type', 'amount']), $regime.' : la facture est due au 401 du fournisseur, à la date de la pièce');
		$this->assertEquals([self::DATE_PROOF, \journal\JournalSetting::JOURNAL_CODE_OD], [$cOperationSettlement->first()['date'], $cOperationSettlement->first()['journalCode']['code']], $regime.' : le règlement est au journal des opérations diverses, à la date du paiement');
		$this->assertEquals([\journal\Operation::DEBIT, $amount['ttc'], $eThirdParty['id']], $this->readLine($cOperationSettlement, self::SUPPLIER, ['type', 'amount', 'thirdParty']), $regime.' : il solde le 401 du fournisseur');
		$this->assertEquals([\journal\Operation::CREDIT, $amount['ttc']], $this->readLine($cOperationSettlement, self::ACCOUNT_ASSOCIATE, ['type', 'amount']), $regime.' : contre le compte courant de l\'associé');
		$this->assertLettered($cOperationInvoice, $cOperationSettlement, $regime.' : les deux lignes du 401 sont lettrées');

		$this->assertRedirectShowsGroups([$cOperationInvoice->first()['hash'], $cOperationSettlement->first()['hash']], $regime);

		$this->assertEquals([], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $regime.' : le même jour, la TVA n\'attend pas');
		$this->assertEquals($hasVat ? 1 : 0, count($this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT)), $regime.' : elle est déductible à la facture');
		$this->assertEquals([], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : le règlement ne porte pas de TVA');

	}

	/**
	 * Un autre jour, par « Un associé », dont le compte courant se crée : une prestation attend au 44589 et bascule
	 * au 44566 dans le règlement, un bien se déduit à la facture.
	 */
	private function checkAccrualOtherDay(string $regime, bool $hasVat, string $charge): void {

		$isService = ($charge === self::ACCOUNT_SERVICE);
		$label = $regime.($isService ? ', prestation' : ', bien');

		[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat);
		$eThirdPartyAssociate = $this->createThirdPartyByName('Associé nouveau '.uniqid());

		$this->assertEquals([], $this->create($eProof, $eThirdParty, WritingLib::ASSOCIATE, $charge, $hasVat, self::DATE_OTHER, $eThirdPartyAssociate), $label.' : payée un autre jour par un nouvel associé, la saisie passe');

		$eAccountAssociate = \account\AccountLib::getAssociate($eThirdPartyAssociate, $this->getFinancialYear());
		$this->assertTrue($eAccountAssociate->notEmpty(), $label.' : son compte courant est créé');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals([self::DATE_PROOF, \journal\Operation::CREDIT, $amount['ttc']], $this->readLine($cOperationInvoice, self::SUPPLIER, ['date', 'type', 'amount']), $label.' : la facture reste à la date de la pièce, due au fournisseur');
		$this->assertEquals([self::DATE_OTHER, \journal\Operation::CREDIT, $amount['ttc'], $eThirdPartyAssociate['id']], $this->readLine($cOperationSettlement, (string)$eAccountAssociate['class'], ['date', 'type', 'amount', 'thirdParty']), $label.' : le règlement crédite le compte courant de l\'associé, à la date du paiement');
		$this->assertLettered($cOperationInvoice, $cOperationSettlement, $label.' : les deux lignes du 401 sont lettrées');

		$isPending = ($hasVat and $isService);

		$this->assertEquals($isPending ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $label.' : la TVA attend au 44589 pour une prestation seulement');
		$this->assertEquals(($hasVat and $isService === FALSE) ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $label.' : un bien se déduit à la facture');

		if($hasVat) {
			$this->assertEquals($isPending ? \account\AccountSetting::VAT_BUY_PENDING_CLASS : \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, $this->readLine($cOperationInvoice, $charge, ['vatAccountNumber'])[0], $label.' : la charge désigne ce compte de TVA');
		}

		$this->assertEquals($isPending ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $label.' : le règlement porte la TVA devenue déductible');
		$this->assertEquals($isPending ? [[\journal\Operation::CREDIT, $amount['vat']]] : [], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $label.' : et solde le 44589');

		if($isPending) {

			$eOperationFlip = $cOperationSettlement->find(fn(\journal\Operation $eOperation) => $eOperation['accountNumber'] === \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT)->first();

			$this->assertEquals([TRUE, 20.0, \journal\Operation::VAT_STD_DEDUCTIBLE], [$eOperationFlip['operation']->empty(), (float)$eOperationFlip['vatRate'], $eOperationFlip['vatRule']], $label.' : la bascule n\'a pas d\'écriture liée et garde son taux');
			$this->assertEquals(0, $cOperationSettlement->find(fn(\journal\Operation $eOperation) => $eOperation['operation']->notEmpty())->count(), $label.' : aucune ligne de TVA n\'est née de la bascule');
			$this->assertEquals([1, 0], [$this->countFlip('2026-07-01', '2026-07-31', $amount['vat']), $this->countFlip('2026-06-01', '2026-06-30', $amount['vat'])], $label.' : la déclaration lit la bascule en juillet, rien en juin');

		}

	}

	/**
	 * Un avoir remboursé à l'associé un autre jour : le règlement va dans l'autre sens, et la TVA de l'avoir
	 * réduit la déduction à sa date, sans attendre le remboursement (CGI art. 271, II, 3, maintenu en
	 * 2027 ; voir aussi CIBS, art. L224-7).
	 */
	private function checkAccrualCreditNote(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat, credit: TRUE);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, credit: TRUE), $regime.' : l\'avoir remboursé à l\'associé passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals([\journal\Operation::DEBIT], $this->readLine($cOperationInvoice, self::SUPPLIER, ['type']), $regime.' : l\'avoir est au débit du 401');
		$this->assertEquals([[\journal\Operation::CREDIT, $amount['ttc']]], $this->getLines($cOperationSettlement, self::SUPPLIER), $regime.' : le règlement crédite le 401');
		$this->assertEquals([[\journal\Operation::DEBIT, $amount['ttc']]], $this->getLines($cOperationSettlement, self::ACCOUNT_ASSOCIATE), $regime.' : et débite le compte courant de l\'associé');
		$this->assertLettered($cOperationInvoice, $cOperationSettlement, $regime.' : lettrés');
		$this->assertEquals($hasVat ? [[\journal\Operation::CREDIT, $amount['vat']]] : [], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : la TVA de l\'avoir crédite le 44566 à la date de l\'avoir');
		$this->assertEquals([[], []], [$this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_PENDING_CLASS)], $regime.' : rien n\'attend au 44589');
		$this->assertEquals([], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : le remboursement ne porte pas de TVA');

	}

	/** L'associé a avancé la somme avant la pièce : le règlement le dit, lettré avec la facture. */
	private function checkAccrualAdvance(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_GOODS, $hasVat, self::DATE_BEFORE), $regime.' : un paiement avant la pièce passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals(self::DATE_BEFORE, $cOperationSettlement->first()['date'], $regime.' : le règlement est daté de l\'avance');
		$this->assertLettered($cOperationInvoice, $cOperationSettlement, $regime.' : lettré avec la facture');

	}

	/**
	 * L'avance d'une prestation : la TVA de la facture attend au 44589, et le règlement, daté avant elle, la
	 * passe au 44566, que la déclaration lit au mois de l'avance.
	 */
	private function checkAccrualAdvanceService(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_BEFORE), $regime.' : l\'avance d\'une prestation passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals(self::DATE_BEFORE, $cOperationSettlement->first()['date'], $regime.' : le règlement est daté de l\'avance');
		$this->assertLettered($cOperationInvoice, $cOperationSettlement, $regime.' : lettré avec la facture');
		$this->assertEquals($hasVat ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperationInvoice, \account\AccountSetting::VAT_BUY_PENDING_CLASS), $regime.' : la TVA de la facture attend au 44589');
		$this->assertEquals($hasVat ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperationSettlement, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : le règlement la passe au 44566');

		if($hasVat) {
			$this->assertEquals([1, 0], [$this->countFlip('2026-05-01', '2026-05-31', $amount['vat']), $this->countFlip('2026-06-01', '2026-06-30', $amount['vat'])], $regime.' : la déclaration lit la bascule au mois de l\'avance, rien au mois de la facture');
		}

	}

	/**
	 * L'associé a avancé la somme dans l'exercice qui précède celui de la pièce, encore ouvert : le règlement s'y
	 * écrit sans lettre, et l'ouverture de l'exercice de la pièce lettre son à-nouveau avec la facture.
	 */
	private function checkAccrualAdvancePreviousYear(string $regime, bool $hasVat): void {

		$eFinancialYearNext = $this->getFinancialYearNext();

		[$eProof, $eThirdParty, $amount, $number] = $this->createProof($hasVat, number: TRUE, date: self::DATE_PROOF_NEXT);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertTrue(WritingLib::getFinancialYearForJournal(WritingLib::getProof($eProof['id']), $this->getFinancialYear())->is($eFinancialYearNext), 'contrôle du décor : la pièce est dans l\'exercice suivant');

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_GOODS, $hasVat, self::DATE_OTHER), $regime.' : une avance dans l\'exercice antérieur passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertEquals([TRUE, TRUE], [$cOperationInvoice->first()['financialYear']->is($eFinancialYearNext), $cOperationSettlement->first()['financialYear']->is($this->getFinancialYear())], $regime.' : la facture est dans l\'exercice de la pièce, le règlement dans celui de l\'avance');
		$this->assertEquals([NULL, NULL], [$this->readLine($cOperationInvoice, self::SUPPLIER, ['lettering'])[0], $this->readLine($cOperationSettlement, self::SUPPLIER, ['lettering'])[0]], $regime.' : sans lettre avant l\'ouverture');

		// L'à-nouveau du règlement que l'ouverture reporte, par le modèle : la clôture n'est pas l'objet du cas
		$eOperationOpening = new \journal\Operation([
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'financialYear' => $eFinancialYearNext,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
			'accountNumber' => self::SUPPLIER,
			'accountLabel' => $this->readLine($cOperationSettlement, self::SUPPLIER, ['accountLabel'])[0],
			'thirdParty' => $eThirdParty,
			'date' => $eFinancialYearNext['startDate'],
			'description' => 'À-nouveau',
			'document' => $number,
			'amount' => $amount['ttc'],
			'type' => \journal\Operation::DEBIT,
			'isOpening' => TRUE,
		]);
		$eOperationOpening['occurredAt'] ??= $eOperationOpening['date'];
		\journal\Operation::model()->insert($eOperationOpening);

		\journal\LetteringLib::letterOpening($eFinancialYearNext);

		$this->assertTrue($this->readLine($cOperationInvoice = $this->readGroup($cOperationInvoice->first()['hash']), self::SUPPLIER, ['lettering'])[0] !== NULL, $regime.' : l\'ouverture lettre la facture avec l\'à-nouveau de l\'avance');

	}

	/**
	 * Un compte courant sans tiers, au plan de l'exercice de la pièce et absent de celui du paiement : rien ne
	 * dit quel compte le règlement créditerait, et le règlement est refusé. Le refus tombe après l'écriture de
	 * la facture, que l'action défait : il se joue sur les deux méthodes, hors de l'action.
	 */
	private function checkAccrualAssociateAccountMissing(string $regime, bool $hasVat): void {

		$eFinancialYearNext = $this->getFinancialYearNext();

		[$eProof, $eThirdParty] = $this->createProof($hasVat, date: self::DATE_PROOF_NEXT);
		$eThirdPartyAssociate = $this->createThirdPartyByName('Associé du décor '.uniqid());
		$eAccountAssociate = \account\AccountLib::getOrCreateAssociate($eThirdPartyAssociate, $eFinancialYearNext);

		// Un numéro libre à chaque régime et sans tiers, par le modèle : aucun geste du plan ne retire le tiers d'un compte courant
		static $index = 0;
		$class = '45519'.(90 + $index++);
		\account\Account::model()->update($eAccountAssociate, ['class' => $class, 'thirdParty' => NULL]);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYearNext);
		\account\AccountLib::emptyCache($this->eStructure, $this->getFinancialYear());

		$this->assertTrue(\account\AccountLib::askByClass($class, $this->getFinancialYear())->empty(), 'contrôle du décor : le compte n\'est pas au plan de l\'exercice du paiement');

		$checked = [
			'eFinancialYear' => $eFinancialYearNext,
			'eFinancialYearPaid' => $this->getFinancialYear(),
			'paidAt' => self::DATE_OTHER,
		];

		$eAccountPaid = WritingLib::getAssociateAccount($class, [], $checked);
		$this->assertTrue($eAccountPaid->empty(), $regime.' : aucun compte courant dans l\'exercice du paiement');

		$fw = new \FailWatch();
		$cOperationSettlement = WritingLib::createAssociateSettlement($this->getStructureFull(), new \Collection(), WritingLib::getProof($eProof['id']), $eAccountPaid, $checked);

		$this->assertEquals([['Operation::paidAt.associateAccount', [FALSE]]], array_map(fn(array $fail) => [$fail[1], $fail[2]], $fw->get()), $regime.' : le règlement est refusé, sur le compte qui manque, avec l\'argument que lit le message');
		$this->assertTrue($cOperationSettlement->empty(), $regime.' : rien ne s\'écrit');

	}

	/**
	 * Payée dans l'exercice suivant : le règlement s'y écrit, sans lettre, puis l'ouverture le lettre avec
	 * l'à-nouveau du 401, par la pièce.
	 */
	private function checkAccrualNextYear(string $regime, bool $hasVat): void {

		$eFinancialYearNext = $this->getFinancialYearNext();

		[$eProof, $eThirdParty, $amount, $number] = $this->createProof($hasVat, number: TRUE);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_NEXT), $regime.' : payée dans l\'exercice suivant, la saisie passe');

		[$cOperationInvoice, $cOperationSettlement] = $this->readGroups($eProof, $eThirdParty);

		$this->assertTrue($cOperationSettlement->first()['financialYear']->is($eFinancialYearNext), $regime.' : le règlement est dans l\'exercice du paiement');
		$this->assertEquals([NULL, NULL], [$this->readLine($cOperationInvoice, self::SUPPLIER, ['lettering'])[0], $this->readLine($cOperationSettlement, self::SUPPLIER, ['lettering'])[0]], $regime.' : sans lettre avant l\'ouverture');
		$this->assertTrue(\account\AccountLib::getAssociate($eAccountAssociate['thirdParty'], $eFinancialYearNext)->notEmpty(), $regime.' : le compte courant de l\'associé est au plan de l\'exercice du paiement');

		// L'à-nouveau que l'ouverture reporte, par le modèle : la clôture n'est pas l'objet du cas
		$eOperationOpening = new \journal\Operation([
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'financialYear' => $eFinancialYearNext,
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
			'accountNumber' => self::SUPPLIER,
			'accountLabel' => $this->readLine($cOperationInvoice, self::SUPPLIER, ['accountLabel'])[0],
			'thirdParty' => $eThirdParty,
			'date' => $eFinancialYearNext['startDate'],
			'description' => 'À-nouveau',
			'document' => $number,
			'amount' => $amount['ttc'],
			'type' => \journal\Operation::CREDIT,
			'isOpening' => TRUE,
		]);
		$eOperationOpening['occurredAt'] ??= $eOperationOpening['date'];
		\journal\Operation::model()->insert($eOperationOpening);

		\journal\LetteringLib::letterOpening($eFinancialYearNext);

		$this->assertTrue($this->readLine($this->readGroup($cOperationSettlement->first()['hash']), self::SUPPLIER, ['lettering'])[0] !== NULL, $regime.' : l\'ouverture lettre le règlement avec l\'à-nouveau');

	}

	/** Sans fournisseur : la ligne du payeur reste au compte courant, à la date de la pièce, sans règlement. */
	private function checkAccrualWithoutSupplier(string $regime, bool $hasVat): void {

		[$eProof] = $this->createProof($hasVat, withThirdParty: FALSE);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals(['Operation::paidAt.thirdParty'], $this->check($eProof, new \thirdParty\ThirdParty(), (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER), $regime.' : sans fournisseur, un autre jour est refusé');
		$this->assertEquals(['Operation::paidAt.thirdParty'], $this->check($eProof, new \thirdParty\ThirdParty(), (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, dateGrid: self::DATE_OTHER), $regime.' : même quand la grille est postée à la date du paiement');
		$this->assertEquals([], $this->create($eProof, new \thirdParty\ThirdParty(), (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_PROOF), $regime.' : le même jour, la saisie passe');

		$cOperation = $this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash']);

		$this->assertEquals([self::DATE_PROOF, \journal\Operation::CREDIT], $this->readLine($cOperation, self::ACCOUNT_ASSOCIATE, ['date', 'type']), $regime.' : la contrepartie est au compte courant de l\'associé');
		$this->assertEquals([], $this->getLines($cOperation, self::SUPPLIER), $regime.' : sans 401');

	}

	/** Un fournisseur, mais pas de 401 au plan : la grille reste au compte courant, à la date de la pièce. */
	private function checkAccrualWithoutSupplierAccount(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();

		// Le 401 sort du plan de l'exercice pour la durée du cas, par le modèle : le plan n'offre aucun geste qui le retire
		$eFinancialYear = $this->getFinancialYear();
		$eAccountSupplier = \account\AccountLib::askByClass(self::SUPPLIER, $eFinancialYear);
		\account\Account::model()->update($eAccountSupplier, ['class' => '4019999']);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

		$this->assertEquals(['Operation::paidAt.supplierAccount'], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, payerLine: (string)$eAccountAssociate['class']), $regime.' : sans 401 au plan, un autre jour est refusé, sur le compte qui manque');
		$this->assertEquals([], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_PROOF, payerLine: (string)$eAccountAssociate['class']), $regime.' : le même jour, la saisie passe');

		\account\Account::model()->update($eAccountSupplier, ['class' => self::SUPPLIER]);
		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

	}

	private function checkAccrualRefusals(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();
		$class = (string)$eAccountAssociate['class'];

		$this->assertEquals(['Operation::paidAt.financialYear'], $this->check($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, self::DATE_CLOSED), $regime.' : un paiement dans un exercice clos est refusé');
		$this->assertEquals(['Operation::paidAt.check'], $this->check($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, '2026-13-45'), $regime.' : une date impossible est refusée');
		$this->assertEquals(['Operation::paidAt.supplier'], $this->check($eProof, $eThirdParty, $class, self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, payerLine: $class), $regime.' : le compte courant dans la grille est refusé');

		// Un payeur que « Payé par » ne propose pas : le 455 lui-même, sans associé
		try {
			$this->check($eProof, $eThirdParty, self::ACCOUNT_ASSOCIATE, self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER);
			$this->assertTrue(FALSE, $regime.' : un payeur forgé est refusé');
		} catch(\NotExpectedAction) {
			$this->assertTrue(TRUE, $regime.' : un payeur forgé est refusé');
		}

		$this->assertEquals([['Operation::paidAt.financialYear', [FALSE]]], $this->checkArguments($eProof, $eThirdParty, $class, self::DATE_CLOSED, FALSE), $regime.' : une facture dit que l\'associé a payé');

		[$eProofCredit, $eThirdPartyCredit] = $this->createProof($hasVat, credit: TRUE);
		$this->assertEquals([['Operation::paidAt.financialYear', [TRUE]]], $this->checkArguments($eProofCredit, $eThirdPartyCredit, $class, self::DATE_CLOSED, TRUE), $regime.' : un avoir dit que le fournisseur a remboursé l\'associé');

		// Le choix rebâtit la ligne du payeur au 401 du fournisseur, sans compte courant à choisir
		$data = $this->selectPaidBy($eProof, WritingLib::ASSOCIATE);
		$this->assertEquals([FALSE, $eThirdParty->getSupplierAccountLabel(), $eThirdParty['id']], [$data->isAssociate, $data->eOperation['accountLabel'], $data->eOperation['thirdParty']['id']], $regime.' : « Un associé » garde la facture au 401');

		$proofWriting = WritingLib::prepareJournal(WritingLib::getProof($eProof['id']), $this->getFinancialYear());
		$this->assertEquals([TRUE, TRUE], [$proofWriting['associateSettlement'], in_array(WritingLib::ASSOCIATE, $proofWriting['associatePayers'], TRUE)], $regime.' : « Payé le » est proposé à l\'associé, avec son règlement');

	}

	/** En trésorerie : une écriture, datée du paiement, au compte courant de l'associé créé avec elle. */
	private function checkCash(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty, $amount] = $this->createProof($hasVat);
		$eThirdPartyAssociate = $this->createThirdPartyByName('Associé nouveau '.uniqid());

		$data = $this->selectPaidBy($eProof, WritingLib::ASSOCIATE);
		$this->assertTrue($data->isAssociate, $regime.' : « Un associé » garde le compte courant dans la grille');

		$this->assertEquals([], $this->create($eProof, $eThirdParty, WritingLib::ASSOCIATE, self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, $eThirdPartyAssociate), $regime.' : payée un autre jour, la saisie passe');

		$cOperation = $this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash']);
		$eAccountAssociate = \account\AccountLib::getAssociate($eThirdPartyAssociate, $this->getFinancialYear());

		$this->assertEquals([self::DATE_OTHER], array_values(array_unique($cOperation->getColumn('date'))), $regime.' : toutes les lignes sont datées du paiement');
		$this->assertEquals([[\journal\Operation::CREDIT, $amount['ttc']]], $this->getLines($cOperation, (string)$eAccountAssociate['class']), $regime.' : la contrepartie est au compte courant de l\'associé');
		$this->assertEquals([], $this->getLines($cOperation, self::SUPPLIER), $regime.' : sans 401');
		$this->assertEquals($hasVat ? [[\journal\Operation::DEBIT, $amount['vat']]] : [], $this->getLines($cOperation, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT), $regime.' : la TVA est déductible au paiement');
		$this->assertEquals(1, \journal\Operation::model()->whereThirdParty($eThirdPartyAssociate)->count(), $regime.' : aucun règlement à part');


	}

	/** En trésorerie, payée dans l'exercice suivant : l'écriture entière s'y range. */
	private function checkCashNextYear(string $regime, bool $hasVat): void {

		$eFinancialYearNext = $this->getFinancialYearNext();

		[$eProof, $eThirdParty] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals([], $this->create($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_NEXT), $regime.' : payée dans l\'exercice suivant, la saisie passe');

		$cOperation = $this->readGroup(Operation::model()->select('hash')->whereProof($eProof)->get()['hash']);

		$this->assertEquals([[self::DATE_NEXT], [$eFinancialYearNext['id']]], [array_values(array_unique($cOperation->getColumn('date'))), array_values(array_unique($cOperation->getColumnCollection('financialYear')->getIds()))], $regime.' : l\'écriture est dans l\'exercice du paiement, à sa date');

	}

	/**
	 * Le compte courant de l'associé s'écrit dans l'exercice de « Payé le », et c'est la forme de cet exercice qui
	 * l'admet (PCG, art. 1214-45), à l'engagement pour le règlement comme en trésorerie pour l'écriture entière :
	 * - une pièce d'un exercice en société payée dans l'exercice suivant, tenu en entreprise individuelle, est
	 *   refusée, que l'associé soit choisi ou nouveau ;
	 * - une pièce d'un exercice en entreprise individuelle payée par un nouvel associé dans l'exercice suivant, tenu
	 *   en société, passe, et le compte courant est crédité dans cet exercice ; payée le jour de la pièce, elle reste
	 *   refusée.
	 */
	private function checkPaidInAnotherForm(string $regime, bool $hasVat): void {

		$eFinancialYear = $this->getFinancialYear();
		$eFinancialYearNext = $this->getFinancialYearNext();

		$legalCategories = [$eFinancialYear['legalCategory'], $eFinancialYearNext['legalCategory']];

		try {

			$this->setLegalCategories(self::LEGAL_CATEGORY_COMPANY, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

			[$eProof, $eThirdParty] = $this->createProof($hasVat);
			$eAccountAssociate = $this->createAssociateAccount();
			$eThirdPartyAssociate = $this->createThirdPartyByName('Associé nouveau '.uniqid());

			$this->assertEquals(['Operation::paidAt.legalCategory'], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_NEXT), $regime.' : pièce en société, payée dans un exercice en entreprise individuelle, le compte courant choisi est refusé');
			$this->assertEquals(['Operation::paidAt.legalCategory'], $this->check($eProof, $eThirdParty, WritingLib::ASSOCIATE, self::ACCOUNT_SERVICE, $hasVat, self::DATE_NEXT, eThirdPartyAssociate: $eThirdPartyAssociate), $regime.' : de même pour un nouvel associé');

			// Le refus dit quoi faire : la facture reste au 401, et le paiement par l'exploitant s'enregistre à sa date, dans
			// l'exercice de ce paiement (PCG, art. 1031-2)
			$message = \journal\AlertUi::getError('Operation::paidAt.legalCategory', []);

			foreach([FALSE => 'la facture', TRUE => 'l\'avoir'] as $credit => $document) {
				$text = $message((bool)$credit);
				$this->assertTrue(str_contains($text, 'Gardez '.$document.' au compte '.self::SUPPLIER.' du fournisseur'), $regime.' : le refus garde '.$document.' au 401, lu : '.$text);
				$this->assertTrue(str_contains($text, 'enregistrez à sa date'), $regime.' : et fait enregistrer le règlement à sa date, lu : '.$text);
				$this->assertTrue(str_contains($text, 'l\'exploitant'), $regime.' : celui de l\'exploitant, lu : '.$text);
			}

			$this->setLegalCategories(\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, self::LEGAL_CATEGORY_COMPANY);

			[$eProof, $eThirdParty] = $this->createProof($hasVat);

			$refused = FALSE;

			try {
				$this->check($eProof, $eThirdParty, WritingLib::ASSOCIATE, self::ACCOUNT_SERVICE, $hasVat, self::DATE_PROOF, eThirdPartyAssociate: $eThirdPartyAssociate);
			} catch(\NotExpectedAction) {
				$refused = TRUE;
			}

			$this->assertTrue($refused, $regime.' : pièce en entreprise individuelle payée le même jour, « Un associé » est refusé');

			$this->assertEquals([], $this->create($eProof, $eThirdParty, WritingLib::ASSOCIATE, self::ACCOUNT_SERVICE, $hasVat, self::DATE_NEXT, $eThirdPartyAssociate), $regime.' : pièce en entreprise individuelle, payée par un nouvel associé dans un exercice en société, la saisie passe');

			$cOperationAssociate = \journal\Operation::model()
				->select(['financialYear', 'date'])
				->whereThirdParty($eThirdPartyAssociate)
				->whereAccountLabel('LIKE', self::ACCOUNT_ASSOCIATE.'%')
				->getCollection();

			$this->assertEquals([[$eFinancialYearNext['id'], self::DATE_NEXT]], $cOperationAssociate->makeArray(fn($eOperation) => [$eOperation['financialYear']['id'], $eOperation['date']]), $regime.' : le compte courant est crédité une fois, dans l\'exercice en société, à la date du paiement');

		} finally {
			$this->setLegalCategories(...$legalCategories);
		}

	}

	/** La forme de l'exercice du décor et de l'exercice suivant, pour la durée de la transaction, sans build(), comme setRegime(). */
	private function setLegalCategories(int $legalCategory, int $legalCategoryNext): void {

		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['legalCategory' => $legalCategory]);
		\financialYear\FinancialYear::model()->update(\financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DATE_NEXT), ['legalCategory' => $legalCategoryNext]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function checkCashRefusals(string $regime, bool $hasVat): void {

		[$eProof, $eThirdParty] = $this->createProof($hasVat);
		$eAccountAssociate = $this->createAssociateAccount();

		$this->assertEquals(['Operation::paidAt.date'], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, dateGrid: self::DATE_PROOF), $regime.' : une grille datée d\'un autre jour que « Payé le » est refusée, pas redatée');
		$this->assertEquals([], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_OTHER, dateGrid: self::DATE_OTHER), $regime.' : datée de « Payé le », elle passe');

		$this->assertEquals(['Operation::paidAt.financialYear'], $this->check($eProof, $eThirdParty, (string)$eAccountAssociate['class'], self::ACCOUNT_SERVICE, $hasVat, self::DATE_CLOSED), $regime.' : un paiement dans un exercice clos est refusé');

	}

	private function checkCashReceipts(string $regime, bool $hasVat): void {

		[$eProof] = $this->createProof($hasVat);

		$this->assertFalse(WritingLib::isWritable($this->getStructureFull(), WritingLib::getProof($eProof['id']), $this->getFinancialYear()), $regime.' : le livre des recettes ne propose pas de saisie');

	}

	private function requireDecor(): bool {

		return (
			$this->requireAccount(self::SUPPLIER) and
			$this->requireAccount(self::ACCOUNT_SERVICE) and
			$this->requireAccount(self::ACCOUNT_GOODS) and
			$this->requireAccount(\account\AccountSetting::VAT_BUY_PENDING_CLASS) and
			$this->assertTrue(WithoutProofLib::getKind($this->getFinancialYear()) !== WithoutProofLib::INDIVIDUAL, 'l\'exercice de la structure '.static::STRUCTURE.' a des associés') and
			$this->assertTrue(\financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DATE_CLOSED)->empty(), 'l\'exercice de '.self::DATE_CLOSED.' est clos')
		);

	}

	/**
	 * Le régime de l'exercice du décor et de l'exercice suivant, pour la durée de la transaction, sans build() :
	 * l'écran de l'exercice refuserait de changer la tenue d'un exercice qui porte des écritures.
	 */
	private function setRegime(string $accountingMode, string $accountingType, bool $hasVat): void {

		$values = ['accountingMode' => $accountingMode, 'accountingType' => $accountingType];

		foreach([$this->getFinancialYear(), \financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DATE_NEXT)] as $eFinancialYear) {

			if($eFinancialYear->notEmpty()) {
				\financialYear\FinancialYear::model()->update($eFinancialYear, $values);
				$eFinancialYear->merge($values);
			}

		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->setStructureHasVat($hasVat);

	}

	/**
	 * L'exercice qui suit celui du décor, ouvert, au régime de celui-ci et avec son plan. Hors Lib et hors build() :
	 * `FinancialYearLib::create()` ouvrirait l'exercice par ses écritures d'ouverture, que le cas pose lui-même.
	 */
	private function getFinancialYearNext(): \financialYear\FinancialYear {

		$eFinancialYearNext = \financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DATE_NEXT);

		if($eFinancialYearNext->notEmpty()) {
			return $eFinancialYearNext;
		}

		$eFinancialYear = $this->getFinancialYear();

		$this->assertEquals('2026-12-31', $eFinancialYear['endDate'], 'contrôle du décor : l\'exercice du décor finit avec l\'année');

		$eFinancialYearNext = new \financialYear\FinancialYear(
			[
				'startDate' => '2027-01-01',
				'endDate' => '2027-12-31',
				'status' => \financialYear\FinancialYear::OPEN,
			]
			+ $eFinancialYear->extracts(['accountingType', 'accountingMode', 'taxSystem', 'plan', 'legalCategory'])
			+ ['createdBy' => \user\ConnectionLib::getOnline()]
		);

		\financialYear\FinancialYear::model()->insert($eFinancialYearNext);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\account\AccountLib::duplicateForFinancialYear($eFinancialYearNext);

		return \financialYear\FinancialYearLib::getOpenFinancialYearByDate(self::DATE_NEXT);

	}

	/**
	 * Une facture lue de 120 € TTC, dont 20 € de TVA à 20 % pour une structure assujettie, d'un montant propre au cas
	 * pour que la déclaration ne confonde pas deux cas.
	 *
	 * @return array{Proof, \thirdParty\ThirdParty, array{ttc: float, ht: float, vat: float}, ?string}
	 */
	private function createProof(bool $hasVat, bool $credit = FALSE, bool $withThirdParty = TRUE, bool $number = FALSE, string $date = self::DATE_PROOF): array {

		$ht = round(100 + mt_rand(1, 9999) / 100, 2);
		$vat = $hasVat ? round($ht * 0.2, 2) : 0.0;
		$ttc = round($ht + $vat, 2);
		$sign = $credit ? -1 : 1;

		$eThirdParty = $withThirdParty ? $this->createThirdPartyByName('Fournisseur de l\'associé '.uniqid()) : new \thirdParty\ThirdParty();
		$document = $number ? 'FA-'.mt_rand(10000, 99999) : NULL;

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['nature'] = $credit ? Proof::CREDIT_NOTE : Proof::INVOICE;
		$eProof['direction'] = Proof::IN;
		$eProof['number'] = $document;
		$eProof['date'] = $date;
		$eProof['amount'] = $sign * $ttc;
		$eProof['vatByRate'] = $hasVat ? [['rate' => 20, 'base' => $sign * $ht, 'amount' => $sign * $vat]] : [];
		$eProof['currency'] = 'EUR';
		$eProof['thirdParty'] = $eThirdParty;

		// Sans build() : ce que la lecture écrit (ReadLib::write()), qui n'est pas l'objet de ces cas
		ProofLib::update($eProof, ['reading', 'nature', 'direction', 'number', 'date', 'amount', 'vatByRate', 'currency', 'thirdParty']);

		return [$eProof, $eThirdParty, ['ttc' => $ttc, 'ht' => $hasVat ? $ht : $ttc, 'vat' => $vat], $document];

	}

	/** Un associé qui a déjà son compte courant, que « Payé par » propose par son numéro. */
	private function createAssociateAccount(): \account\Account {

		$eThirdParty = $this->createThirdPartyByName('Associé du décor '.uniqid());

		return \account\AccountLib::getOrCreateAssociate($eThirdParty, $this->getFinancialYear());

	}

	/**
	 * La grille que poste la saisie : la charge, puis la ligne du payeur. À l'engagement, avec un fournisseur, elle
	 * est au 401 (WritingLib::getPayerColumn()) ; sinon au compte courant choisi, ou absente sous « Un associé »,
	 * désactivée tant que l'enregistrement ne crée pas le compte.
	 */
	private function getInput(Proof $eProof, \thirdParty\ThirdParty $eThirdParty, string $paidBy, string $charge, bool $hasVat, string $paidAt, \thirdParty\ThirdParty $eThirdPartyAssociate = new \thirdParty\ThirdParty(), bool $credit = FALSE, ?string $payerLine = NULL, ?string $dateGrid = NULL): array {

		$eProofRead = WritingLib::getProof($eProof['id']);
		$ttc = abs($eProofRead['amount']);
		$vat = $hasVat ? abs((float)$eProofRead['vatByRate'][0]['amount']) : 0.0;
		$ht = round($ttc - $vat, 2);

		$typeCharge = $credit ? \journal\Operation::CREDIT : \journal\Operation::DEBIT;
		$typePayer = $credit ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;

		$eFinancialYear = WritingLib::getFinancialYearForJournal($eProofRead, $this->getFinancialYear());
		$isSettlement = WritingLib::isAssociateSettlement($eFinancialYear, $eProofRead, $paidBy);

		// Comme l'écran (`ProofWriting.applyPaidAt()`) : en trésorerie, la grille suit « Payé le » ; à l'engagement, elle reste à la date de la pièce
		$dateGrid ??= $eFinancialYear->isAccrualEnabled() ? $eProofRead['date'] : $paidAt;
		$payerLine ??= $isSettlement ? self::SUPPLIER : $paidBy;

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => $paidBy,
			'paidAt' => $paidAt,
			'financialYear' => (string)$eFinancialYear['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'date' => [0 => $dateGrid, 1 => $dateGrid],
			'accountNumber' => [0 => $payerLine, 1 => $charge],
			'accountLabel' => [
				0 => ($payerLine === self::SUPPLIER) ? $eThirdParty->getSupplierAccountLabel() : \account\AccountLabelLib::pad($payerLine),
				1 => \account\AccountLabelLib::pad($charge),
			],
			'description' => [0 => 'Facture', 1 => 'Facture'],
			'document' => [0 => (string)$eProofRead['number'], 1 => (string)$eProofRead['number']],
			'thirdParty' => [0 => ($payerLine === self::SUPPLIER) ? (string)$eThirdParty['id'] : '', 1 => ''],
			'type' => [0 => $typePayer, 1 => $typeCharge],
			'amount' => [0 => (string)$ttc, 1 => (string)$ht],
			'vatRate' => [0 => '0', 1 => $hasVat ? '20' : '0'],
			'vatValue' => [0 => '0', 1 => (string)$vat],
			'vatRule' => [0 => NULL, 1 => \journal\Operation::VAT_STD],
		];

		if($paidBy === WritingLib::ASSOCIATE) {

			$input['associate'] = [0 => (string)$eThirdPartyAssociate['id']];

			if($isSettlement === FALSE) {
				unset($input['accountNumber'][0], $input['accountLabel'][0], $input['thirdParty'][0]);
			}

		}

		return $input;

	}

	/** La saisie par l'action de la page, quand elle doit passer : les refus, vide quand elle passe. */
	private function create(Proof $eProof, \thirdParty\ThirdParty $eThirdParty, string $paidBy, string $charge, bool $hasVat, string $paidAt, \thirdParty\ThirdParty $eThirdPartyAssociate = new \thirdParty\ThirdParty(), bool $credit = FALSE): array {

		$action = $this->runPage('doCreate', 'POST', $this->getInput($eProof, $eThirdParty, $paidBy, $charge, $hasVat, $paidAt, $eThirdPartyAssociate, $credit));
		$this->action = $action;

		if(($action instanceof \FailAction) === FALSE) {
			return [];
		}

		return $this->getFailNames(new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action));

	}

	/** Les refus de la saisie, par checkJournal(), qui la juge avant d'écrire, dans la transaction qu'ouvre doCreate. */
	private function check(Proof $eProof, \thirdParty\ThirdParty $eThirdParty, string $paidBy, string $charge, bool $hasVat, string $paidAt, ?string $payerLine = NULL, ?string $dateGrid = NULL, bool $credit = FALSE, \thirdParty\ThirdParty $eThirdPartyAssociate = new \thirdParty\ThirdParty()): array {

		$eStructure = $this->getStructureFull();
		$eStructure['eFinancialYear'] = $this->getFinancialYear();

		$fw = new \FailWatch();

		\journal\Operation::model()->beginTransaction();

		try {
			WritingLib::checkJournal($eStructure, $eProof['id'], $paidBy, $this->getInput($eProof, $eThirdParty, $paidBy, $charge, $hasVat, $paidAt, $eThirdPartyAssociate, credit: $credit, payerLine: $payerLine, dateGrid: $dateGrid), forUpdate: TRUE);
		} finally {
			\journal\Operation::model()->commit();
		}

		return $this->getFailNames($fw);

	}

	private function selectPaidBy(Proof $eProof, string $paidBy): \stdClass {

		$action = $this->runPage('selectPaidBy', 'POST', ['proof' => (string)$eProof['id'], 'index' => '0', 'paidBy' => $paidBy], 'proof/writing');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	private function getFailNames(\FailWatch $fw): array {
		return array_values(array_unique(array_column($fw->get(), 1)));
	}

	/** Les refus avec leurs arguments, que le message lit (l'avoir dit « rembourse »), dans la transaction qu'ouvre doCreate. */
	private function checkArguments(Proof $eProof, \thirdParty\ThirdParty $eThirdParty, string $paidBy, string $paidAt, bool $credit): array {

		$fw = $this->checkInput($eProof, $paidBy, $this->getInput($eProof, $eThirdParty, $paidBy, self::ACCOUNT_SERVICE, FALSE, $paidAt, credit: $credit));

		return array_map(fn(array $fail) => [$fail[1], $fail[2]], $fw->get());

	}

	private function checkInput(Proof $eProof, string $paidBy, array $input): \FailWatch {

		$eStructure = $this->getStructureFull();
		$eStructure['eFinancialYear'] = $this->getFinancialYear();

		$fw = new \FailWatch();

		\journal\Operation::model()->beginTransaction();

		try {
			WritingLib::checkJournal($eStructure, $eProof['id'], $paidBy, $input, forUpdate: TRUE);
		} finally {
			\journal\Operation::model()->commit();
		}

		return $fw;

	}

	/**
	 * L'arrivée au livre journal après la saisie désigne la facture et son règlement (décidé le 2026-12-14), et le
	 * livre journal les montre tous deux, par le même chemin que l'écran : `applySearch()` sur le `hash` de l'adresse.
	 */
	private function assertRedirectShowsGroups(array $hashes, string $regime): void {

		sort($hashes);

		$this->assertEquals(TRUE, $this->action instanceof \RedirectAction, $regime.' : la saisie renvoie au livre journal');

		parse_str((string)parse_url(new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($this->action), PHP_URL_QUERY), $query);

		$hashesUrl = explode(',', $query['hash'] ?? '');
		sort($hashesUrl);

		$this->assertEquals($hashes, $hashesUrl, $regime.' : l\'adresse d\'arrivée désigne la facture et son règlement');

		$hashesShown = \journal\OperationLib::applySearch(new \Search([
				'financialYear' => new \financialYear\FinancialYear(),
				'hash' => $query['hash'],
			]))
			->select(['hash'])
			->getCollection()
			->getColumn('hash');

		$hashesShown = array_values(array_unique($hashesShown));
		sort($hashesShown);

		$this->assertEquals($hashes, $hashesShown, $regime.' : le livre journal montre les deux groupes, le 401/455 compris');

	}

	/**
	 * Le groupe de la facture, qui porte le justificatif, et celui de son règlement, l'autre groupe où paraît le
	 * 401 du fournisseur.
	 *
	 * @return \Collection[]
	 */
	private function readGroups(Proof $eProof, \thirdParty\ThirdParty $eThirdParty): array {

		$hash = Operation::model()->select('hash')->whereProof($eProof)->get()['hash'];

		$hashSettlement = \journal\Operation::model()
			->select('hash')
			->whereThirdParty($eThirdParty)
			->whereHash('!=', $hash)
			->whereIsOpening(FALSE)
			->get()['hash'] ?? '';

		return [$this->readGroup($hash), $this->readGroup($hashSettlement)];

	}

	private function readGroup(string $hash): \Collection {

		return \journal\Operation::model()
			->select([
				'id', 'hash', 'date', 'financialYear', 'journalCode' => ['code'], 'accountNumber', 'accountLabel', 'thirdParty',
				'type', 'amount', 'vatRate', 'vatRule', 'vatAccountNumber', 'operation', 'lettering', 'description', 'document',
			])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** Les valeurs de la ligne du compte, l'élément délégué par son identifiant. */
	private function readLine(\Collection $cOperation, string $class, array $properties): array {

		$eOperation = $cOperation->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class))->first();

		if($eOperation === NULL) {
			return [];
		}

		$values = [];

		foreach($properties as $property) {

			if($eOperation[$property] instanceof \Element) {
				$values[] = $eOperation[$property]->empty() ? NULL : $eOperation[$property]['id'];
			} else if($property === 'amount') {
				$values[] = (float)$eOperation[$property];
			} else {
				$values[] = $eOperation[$property];
			}

		}

		return $values;

	}

	/** Le sens et le montant des lignes du compte. */
	private function getLines(\Collection $cOperation, string $class): array {

		return array_values($cOperation
			->find(fn(\journal\Operation $eOperation) => \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], $class))
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['type'], (float)$eOperation['amount']]));

	}

	private function assertLettered(\Collection $cOperationInvoice, \Collection $cOperationSettlement, string $message): void {

		$letteringInvoice = $this->readLine($cOperationInvoice, self::SUPPLIER, ['lettering'])[0] ?? NULL;
		$letteringSettlement = $this->readLine($cOperationSettlement, self::SUPPLIER, ['lettering'])[0] ?? NULL;

		$this->assertTrue($letteringInvoice !== NULL and $letteringInvoice === $letteringSettlement, $message);

	}

	/** Les bascules de TVA du montant, dans la période que lit la déclaration. */
	private function countFlip(string $from, string $to, float $amount): int {

		return \vat\VatLib::getPendingFlipOperations(new \Search(['financialYear' => $this->getFinancialYear(), 'vatPendingFrom' => $from, 'maxDate' => $to]))
			->find(fn(\journal\Operation $eOperation) => round((float)$eOperation['amount'], 2) === $amount)
			->count();

	}

}
?>

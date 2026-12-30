<?php
namespace proof;

/**
 * La facture ou l'avoir d'un justificatif, saisi depuis sa fiche et payé par l'opération bancaire à laquelle il est
 * rattaché, quand le règlement est déjà au journal avec sa ligne de banque. À l'engagement, la page écrirait un second
 * règlement (`\journal\OperationCreateLib::create()`) :
 * - elle le demande avant, et un refus ne laisse ni la facture, ni son lien au justificatif, ni l'opération traitée ;
 * - la case laisse passer la facture et son règlement, lettrés ensemble ;
 * - rattacher l'écriture attribue l'opération, et la facture ne s'enregistre plus ensuite : l'écran n'offre le bouton qu'à
 *   une écriture qui n'est que l'achat, en disant la TVA qu'elle ne déduit pas, ou au règlement déjà lettré au compte du
 *   fournisseur. Quand l'écriture est le règlement sans lettre, il demande d'enregistrer d'abord la facture, si elle n'est
 *   pas déjà au journal ;
 * - il ne choisit pas face à un acompte, une attente ou un emprunt, même avec ses frais, à une part privée ou à un autre
 *   fournisseur : il renvoie à la fiche et dit le geste selon ce que l'écriture contient, puis, quand la facture reste
 *   due, comment la solder et la TVA à vérifier ;
 * - une échéance ne s'enregistre jamais sans l'opération : son règlement déjà au journal se supprime avant, s'il le peut ;
 * - « Pas encore payé » n'écrit que la facture : rien n'est demandé ;
 * - en trésorerie, la charge payée par l'opération s'écrit comme avant.
 *
 * Lancement : dev/test package=proof file=WritingBankLine
 */
class WritingBankLineTest extends WritingOpenInvoiceFixtureTest {

	// Ce qu'un achat payé mouvemente, avec le compte du fournisseur
	private const BALANCE_CLASSES = ['6', '445', '512'];

	public function testAccrual(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, $hasVat);

			foreach([Proof::INVOICE, Proof::CREDIT_NOTE] as $nature) {

				$label = ($hasVat ? 'assujettie' : 'non assujettie').', '.$nature.' : ';

				[$eProof, $eCashflow, $eThirdParty] = $this->createAttached($hasVat, nature: $nature);
				$key = $this->createSettlement($eCashflow);

				$action = $this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW));

				if($this->assertTrue($action instanceof \ViewAction, $label.'la page répond par la case, '.get_class($action).' '.json_encode($this->getFails($action))) === FALSE) {
					continue;
				}

				$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

				$this->assertEquals(':doCreateAlert', new \ReflectionProperty(\ViewAction::class, 'path')->getValue($action), $label.'la vue des doutes');
				$this->assertEquals([[$key], ['Cashflow::writingAlert.bankLine']], [array_column($data->writingAlerts, 'key'), $this->getFailNames($data->fw)], $label.'la case nomme la ligne de banque, sous un seul refus');
				$this->assertEquals([0, FALSE, \bank\Cashflow::WAITING, 0], $this->getState($eProof, $eCashflow, $eThirdParty), $label.'le refus ne laisse ni la facture, ni son justificatif, ni son règlement');

				$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, [$key]));

				$this->assertTrue($action instanceof \ViewAction === FALSE and $this->getFails($action) === [], $label.'la case cochée, la page enregistre, '.get_class($action).' '.json_encode($this->getFails($action)));
				$this->assertEquals([2, TRUE, \bank\Cashflow::ALLOCATED, 2], $this->getState($eProof, $eCashflow, $eThirdParty), $label.'la facture, puis son règlement par l\'opération');
				$this->assertEquals(0.0, $this->getDebt($eThirdParty), $label.'le fournisseur est soldé');

			}

		}

	}

	/** Ce que l'écran dit de chaque écriture trouvée : l'achat lui-même, le règlement de la facture, lettré ou non, ou rien de sûr. */
	public function testPiece(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$settlement = \bank\WritingAlertLib::PIECE_SETTLEMENT;
		$lettered = \bank\WritingAlertLib::PIECE_SETTLEMENT_LETTERED;
		$purchase = \bank\WritingAlertLib::PIECE_PURCHASE;
		$installment = \bank\WritingAlertLib::PIECE_INSTALLMENT;
		$unknown = \bank\WritingAlertLib::PIECE_UNKNOWN;

		// Le cas indécis, avec ce qui reste à faire une fois l'écriture rattachée : solder la facture, et vérifier sa TVA
		$due = $unknown.', facture due';
		$vatDeducted = $due.', TVA déjà déduite';

		// L'achat dont l'écriture ne déduit rien, quand la pièce a une TVA
		$vatMissing = $purchase.', TVA absente';

		$texts = [
			Proof::INVOICE => [
				$settlement => 'Si c\'est le règlement de cette facture et qu\'elle n\'est pas encore au journal, enregistrez-la avec « Pas encore payé », puis rattachez l\'écriture à l\'opération bancaire. Si la facture est déjà au journal, ou comprise dans votre bilan d\'ouverture, rattachez seulement l\'écriture.',
				$lettered => 'L\'écriture du {date} est déjà lettrée au compte du fournisseur. Si c\'est avec cette facture, la facture est déjà au journal, rattachez l\'écriture au lieu d\'enregistrer la facture.',
				$purchase => 'Si c\'est l\'achat de cette facture, rattachez l\'écriture au lieu d\'enregistrer la facture.',
				$vatMissing => 'Si c\'est l\'achat de cette facture, rattachez l\'écriture au lieu d\'enregistrer la facture. L\'écriture du {date} ne déduit aucune TVA. Si celle de la facture est déductible et n\'est pas déjà déduite par une autre écriture, corrigez l\'écriture au journal avant de la rattacher ou, si elle n\'est plus modifiable, enregistrez une écriture de correction.',
				$unknown => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà la facture, rattachez-la à l\'opération bancaire au lieu d\'enregistrer la facture. Si elle n\'en contient que le règlement et que la facture n\'est pas encore au journal, enregistrez d\'abord la facture avec « Pas encore payé », puis rattachez l\'écriture à l\'opération bancaire. Si la facture est déjà au journal, ou comprise dans votre bilan d\'ouverture, rattachez seulement l\'écriture.',
				$due => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà la facture, rattachez-la à l\'opération bancaire au lieu d\'enregistrer la facture. Si elle n\'en contient que le règlement et que la facture n\'est pas encore au journal, enregistrez d\'abord la facture avec « Pas encore payé », puis rattachez l\'écriture à l\'opération bancaire. Si la facture est déjà au journal, ou comprise dans votre bilan d\'ouverture, rattachez seulement l\'écriture. Si ce règlement n\'est pas en entier au compte du fournisseur, la facture reste due de la différence. Si le fournisseur a bien reçu cette différence, soldez ensuite la facture au journal, à son numéro, par les comptes où la différence a été enregistrée.',
				$vatDeducted => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà la facture, rattachez-la à l\'opération bancaire au lieu d\'enregistrer la facture. Si elle n\'en contient que le règlement et que la facture n\'est pas encore au journal, enregistrez d\'abord la facture avec « Pas encore payé », puis rattachez l\'écriture à l\'opération bancaire. Si la facture est déjà au journal, ou comprise dans votre bilan d\'ouverture, rattachez seulement l\'écriture. Si ce règlement n\'est pas en entier au compte du fournisseur, la facture reste due de la différence. Si le fournisseur a bien reçu cette différence, soldez ensuite la facture au journal, à son numéro, par les comptes où la différence a été enregistrée. Vérifiez alors que la TVA de l\'écriture du {date} n\'est pas déduite une seconde fois avec celle de la facture.',
			],
			Proof::CREDIT_NOTE => [
				$settlement => 'Si c\'est le remboursement de cet avoir et qu\'il n\'est pas encore au journal, enregistrez-le avec « Pas encore remboursé », puis rattachez l\'écriture à l\'opération bancaire. Si l\'avoir est déjà au journal, ou compris dans votre bilan d\'ouverture, rattachez seulement l\'écriture.',
				$lettered => 'L\'écriture du {date} est déjà lettrée au compte du fournisseur. Si c\'est avec cet avoir, l\'avoir est déjà au journal, rattachez l\'écriture au lieu d\'enregistrer l\'avoir.',
				$purchase => 'Si c\'est l\'écriture de cet avoir, rattachez-la au lieu d\'enregistrer l\'avoir.',
				$vatMissing => 'Si c\'est l\'écriture de cet avoir, rattachez-la au lieu d\'enregistrer l\'avoir. L\'écriture du {date} ne reprend aucune TVA. Si celle de l\'avoir est à reprendre et n\'est pas déjà reprise par une autre écriture, corrigez l\'écriture au journal avant de la rattacher ou, si elle n\'est plus modifiable, enregistrez une écriture de correction.',
				$unknown => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà l\'avoir, rattachez-la à l\'opération bancaire au lieu d\'enregistrer l\'avoir. Si elle n\'en contient que le remboursement et que l\'avoir n\'est pas encore au journal, enregistrez d\'abord l\'avoir avec « Pas encore remboursé », puis rattachez l\'écriture à l\'opération bancaire. Si l\'avoir est déjà au journal, ou compris dans votre bilan d\'ouverture, rattachez seulement l\'écriture.',
				$due => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà l\'avoir, rattachez-la à l\'opération bancaire au lieu d\'enregistrer l\'avoir. Si elle n\'en contient que le remboursement et que l\'avoir n\'est pas encore au journal, enregistrez d\'abord l\'avoir avec « Pas encore remboursé », puis rattachez l\'écriture à l\'opération bancaire. Si l\'avoir est déjà au journal, ou compris dans votre bilan d\'ouverture, rattachez seulement l\'écriture. Si ce remboursement n\'est pas en entier au compte du fournisseur, l\'avoir reste à rembourser de la différence. Si le fournisseur a bien versé cette différence, soldez ensuite l\'avoir au journal, à son numéro, par les comptes où la différence a été enregistrée.',
				$vatDeducted => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche. Si elle contient déjà l\'avoir, rattachez-la à l\'opération bancaire au lieu d\'enregistrer l\'avoir. Si elle n\'en contient que le remboursement et que l\'avoir n\'est pas encore au journal, enregistrez d\'abord l\'avoir avec « Pas encore remboursé », puis rattachez l\'écriture à l\'opération bancaire. Si l\'avoir est déjà au journal, ou compris dans votre bilan d\'ouverture, rattachez seulement l\'écriture. Si ce remboursement n\'est pas en entier au compte du fournisseur, l\'avoir reste à rembourser de la différence. Si le fournisseur a bien versé cette différence, soldez ensuite l\'avoir au journal, à son numéro, par les comptes où la différence a été enregistrée. Vérifiez alors que la TVA de l\'écriture du {date} n\'est pas reprise une seconde fois avec celle de l\'avoir.',
			],
			// Une échéance ne s'enregistre jamais sans son règlement : « Pas encore payé » ne s'y propose pas
			Proof::PAYMENT_SCHEDULE => [
				$installment => 'Si c\'est le règlement de cette échéance, supprimez l\'écriture du {date} depuis sa fiche avant d\'enregistrer l\'échéance.',
				$unknown => 'Si cette écriture correspond à l\'opération bancaire, consultez sa fiche pour voir si elle contient déjà l\'échéance ou son règlement, avant d\'enregistrer.',
			],
		];

		// Un montant que rien d'autre ne porte dans la structure, dont le sixième tombe au centime juste
		$vat = round(mt_rand(300000, 900000) / 100, 2);
		$amount = round(6 * $vat, 2);
		$amountExcludingVat = round(5 * $vat, 2);

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du justificatif '.uniqid());
		$eThirdPartyOther = $this->createThirdPartyByName('Autre fournisseur '.uniqid());

		$purchaseLines = [[self::ACCOUNT_PURCHASE, $amountExcludingVat], [self::VAT_DEDUCTIBLE, $vat]];

		// Sans LetteringLib, qui demande la pièce en face : seule compte ici la lettre des lignes de ce compte
		$letter = fn(string $class, string $lettering, ?string $letteredAt) => fn(string $hash) => \journal\Operation::model()
			->whereHash($hash)
			->whereAccountLabel('LIKE', $class.'%')
			->update(['lettering' => $lettering, 'letteredAt' => $letteredAt]);

		foreach([
			'401 et banque' => [[[self::SUPPLIER, $amount]], $settlement, $installment, NULL],
			'404 et banque' => [[[self::ASSET_SUPPLIER, $amount]], $settlement, $installment, NULL],
			'401 et banque, validés' => [[[self::SUPPLIER, $amount]], $settlement, $unknown, $this->freeze(...)],
			'deux lignes au 401 et banque' => [[[self::SUPPLIER, $amountExcludingVat], [self::SUPPLIER, $vat]], $settlement, $unknown, NULL],
			'401 au nom du fournisseur et banque' => [[[self::SUPPLIER, $amount, $eThirdParty]], $settlement, $installment, NULL],
			'401 et banque, lettré en entier' => [[[self::SUPPLIER, $amount]], $lettered, $unknown, $letter(self::SUPPLIER, 'AA', \Clock::date())],
			'401 et banque, lettré en partie' => [[[self::SUPPLIER, $amount]], $lettered, $unknown, $letter(self::SUPPLIER, 'aa', NULL)],
			'401 lettré, 404 sans lettre, au nom du fournisseur, et banque' => [[[self::SUPPLIER, $amountExcludingVat, $eThirdParty], [self::ASSET_SUPPLIER, $vat, $eThirdParty]], $lettered, $unknown, $letter(self::SUPPLIER, 'AA', \Clock::date())],
			// Un FEC lettre aussi le compte de banque
			'401 et banque, seule la banque lettrée' => [[[self::SUPPLIER, $amount]], $settlement, $installment, $letter((string)\account\AccountSetting::BANK_ACCOUNT_CLASS, 'AA', \Clock::date())],
			'charge et banque' => [[[self::ACCOUNT_PURCHASE, $amount]], $vatMissing, $unknown, NULL],
			'charge, TVA et banque' => [$purchaseLines, $purchase, $unknown, NULL],
			'charge au nom du fournisseur et banque' => [[[self::ACCOUNT_PURCHASE, $amount, $eThirdParty]], $vatMissing, $unknown, NULL],
			'charge, TVA autoliquidée et banque' => [[[self::ACCOUNT_PURCHASE, $amount], [\account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS, $vat], [\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, -$vat]], $purchase, $unknown, NULL],
			'immobilisation et banque' => [[[self::ASSET, $amount]], $vatMissing, $unknown, NULL],
			// Le rabais est une charge créditée : il reste dans l'achat
			'charge, rabais obtenu et banque' => [[[self::ACCOUNT_PURCHASE, round($amount + 10, 2)], ['609', -10.0]], $vatMissing, $unknown, NULL],
			'facture et règlement dans la même écriture' => [[...$purchaseLines, [self::SUPPLIER, -$amount], [self::SUPPLIER, $amount]], $purchase, $unknown, NULL],
			'401, frais et banque' => [[[self::SUPPLIER, round($amount - 10, 2)], ['627', 10.0]], $due, $unknown, NULL],
			'401 au nom du fournisseur, frais et banque' => [[[self::SUPPLIER, round($amount - 10, 2), $eThirdParty], ['627', 10.0]], $due, $unknown, NULL],
			// Le compte du fournisseur a plus que la banque : la facture est soldée
			'401 au nom du fournisseur, escompte et banque' => [[[self::SUPPLIER, round($amount + 10, 2), $eThirdParty], ['765', -10.0]], $unknown, $unknown, NULL],
			'facture du double, réglée à moitié' => [[[self::ACCOUNT_PURCHASE, round(2 * $amount, 2)], [self::SUPPLIER, round(-2 * $amount, 2)], [self::SUPPLIER, $amount]], $due, $unknown, NULL],
			'acompte et banque' => [[[self::SUPPLIER_DEPOSIT, $amount]], $due, $unknown, NULL],
			'acompte au nom du fournisseur et banque' => [[[self::SUPPLIER_DEPOSIT, $amount, $eThirdParty]], $due, $unknown, NULL],
			'acompte hors taxe, sa TVA et banque' => [[[self::SUPPLIER_DEPOSIT, $amountExcludingVat], [self::VAT_DEDUCTIBLE, $vat]], $vatDeducted, $unknown, NULL],
			'acompte hors taxe, sa TVA en attente et banque' => [[[self::SUPPLIER_DEPOSIT, $amountExcludingVat], [\account\AccountSetting::VAT_BUY_PENDING_CLASS, $vat]], $due, $unknown, NULL],
			'acompte hors taxe, sa TVA déduite et en attente, et banque' => [[[self::SUPPLIER_DEPOSIT, $amountExcludingVat], [self::VAT_DEDUCTIBLE, round($vat - 1, 2)], [\account\AccountSetting::VAT_BUY_PENDING_CLASS, 1.0]], $vatDeducted, $unknown, NULL],
			// La contrepartie de la TVA est dans l'écriture, et la TVA est déduite quand même
			'acompte, sa TVA régularisée et banque' => [[[self::SUPPLIER_DEPOSIT, $amount], [self::VAT_DEDUCTIBLE, $vat], [\account\AccountSetting::VAT_TO_REGULATE_CLASS, -$vat]], $vatDeducted, $unknown, NULL],
			'acompte, sa TVA autoliquidée et banque' => [[[self::SUPPLIER_DEPOSIT, $amount], [\account\AccountSetting::VAT_DEDUCTIBLE_INTRACOM_CLASS, $vat], [\account\AccountSetting::VAT_TO_PAY_INTRACOM_CLASS, -$vat]], $vatDeducted, $unknown, NULL],
			'attente, TVA reprise et banque' => [[['471', round($amount + $vat, 2)], [self::VAT_DEDUCTIBLE, -$vat]], $due, $unknown, NULL],
			'attente et banque' => [[['471', $amount]], $due, $unknown, NULL],
			// Les frais sont une charge dans le sens de l'achat : c'est l'autre ligne qui dit que l'achat n'est pas passé
			'acompte, frais et banque' => [[[self::SUPPLIER_DEPOSIT, round($amount - 10, 2)], ['627', 10.0]], $due, $unknown, NULL],
			'attente, frais et banque' => [[['471', round($amount - 10, 2)], ['627', 10.0]], $due, $unknown, NULL],
			'échéance d\'emprunt et banque' => [[['164', $amountExcludingVat], ['661', $vat]], $due, $unknown, NULL],
			'charge payée par deux banques' => [[[self::ACCOUNT_PURCHASE, round($amount + 10, 2)], ['5121', -10.0]], $due, $unknown, NULL],
			// En classe 2 comme une immobilisation, mais versés avant elle
			'acompte sur immobilisation corporelle et banque' => [[['238', $amount]], $due, $unknown, NULL],
			'acompte sur immobilisation incorporelle et banque' => [[['237', $amount]], $due, $unknown, NULL],
			'acompte sur immobilisation hors taxe, sa TVA et banque' => [[['238', $amountExcludingVat], [self::VAT_DEDUCTIBLE, $vat]], $vatDeducted, $unknown, NULL],
			'TVA à payer, arrondi et banque' => [[['44551', round($amount - 0.4, 2)], ['658', 0.4]], $due, $unknown, NULL],
			'TVA déductible et banque' => [[[self::VAT_DEDUCTIBLE, $amount]], $vatDeducted, $unknown, NULL],
			// La charge y est, mais dans l'autre sens : elle ne dit pas que l'achat est passé
			'TVA déductible, rabais obtenu et banque' => [[[self::VAT_DEDUCTIBLE, round($amount + 10, 2)], ['609', -10.0]], $vatDeducted, $unknown, NULL],
			'charge, part privée et banque' => [[[self::ACCOUNT_PURCHASE, $amountExcludingVat], ['108', $vat]], $due, $unknown, NULL],
			'charge au nom d\'un autre fournisseur et banque' => [[[self::ACCOUNT_PURCHASE, $amount, $eThirdPartyOther]], $due, $unknown, NULL],
			'401 d\'un autre fournisseur et banque' => [[[self::SUPPLIER, $amount, $eThirdPartyOther]], $due, $unknown, NULL],
			// La TVA est celle de la facture de l'autre, et celui-ci est soldé : rien ne reste à passer
			'facture d\'un autre fournisseur et règlement de celui-ci' => [[...$purchaseLines, [self::SUPPLIER, -$amount, $eThirdPartyOther], [self::SUPPLIER, $amount, $eThirdParty]], $unknown, $unknown, NULL],
			'règlement de deux fournisseurs' => [[[self::SUPPLIER, $amountExcludingVat, $eThirdParty], [self::SUPPLIER, $vat, $eThirdPartyOther]], $due, $unknown, NULL],
			'401 au nom du fournisseur, 401 sans tiers et banque' => [[[self::SUPPLIER, $amountExcludingVat, $eThirdParty], [self::SUPPLIER, $vat]], $due, $unknown, NULL],
			'deux comptes 401 sans tiers et banque' => [[['4011', $amountExcludingVat], ['4012', $vat]], $due, $unknown, NULL],
			'facture et règlement à deux comptes 401 sans tiers' => [[...$purchaseLines, ['4011', -$amount], ['4012', $amount]], $vatDeducted, $unknown, NULL],
		] as $name => [$lines, $piece, $pieceInstallment, $change]) {

			foreach([
				Proof::INVOICE => [\bank\Cashflow::DEBIT, $piece],
				Proof::CREDIT_NOTE => [\bank\Cashflow::CREDIT, $piece],
				Proof::PAYMENT_SCHEDULE => [\bank\Cashflow::DEBIT, $pieceInstallment],
			] as $nature => [$type, $case]) {

				$pieceExpected = [$due => $unknown, $vatDeducted => $unknown, $vatMissing => $purchase][$case] ?? $case;
				$sign = ($type === \bank\Cashflow::DEBIT) ? 1 : -1;

				$label = $name.', '.$nature.' : ';

				$eCashflow = $this->createBankCashflow($type, -$sign * $amount, 'Opération du justificatif');
				$hash = $this->createPiece($eCashflow, $lines);

				if($change !== NULL) {
					$change($hash);
				}

				$fw = new \FailWatch();
				$alerts = \bank\WritingAlertLib::checkProof($this->getStructureFull(), new \Collection([$eCashflow['id'] => $eCashflow]), new Proof([
					'nature' => $nature,
					'thirdParty' => $eThirdParty,
					'vatByRate' => [['rate' => 20, 'base' => $sign * $amountExcludingVat, 'amount' => $sign * $vat]],
				]), []);

				$this->assertEquals([[$this->getKey($hash)], [$pieceExpected]], [array_column($alerts, 'key'), array_column($alerts, 'piece')], $label.'ce que l\'écriture est pour la pièce');

				$h = new \bank\CashflowUi()->getAllocateAlert($alerts);
				$text = $this->getText($h);

				preg_match('/n\'est rattachée à aucune opération du même compte bancaire\. (.*?)(?: Rattacher l\'opération bancaire à l\'écriture du [0-9\/]{10})? L\'écriture du [0-9\/]{10} ne correspond pas à l\'opération bancaire du [0-9\/]{10}/u', $text, $match);

				// createPiece() date l'écriture du jour de l'opération
				$this->assertEquals(str_replace('{date}', \util\DateUi::numeric($eCashflow['date']), $texts[$nature][$case]), $match[1] ?? $text, $label.'la consigne, entière et seule');
				$this->assertEquals(in_array($pieceExpected, [$purchase, $lettered], TRUE), str_contains($h, 'cashflow:attach'), $label.'le bouton de rattachement');
				$this->assertEquals(
					in_array($pieceExpected, [$unknown, $installment], TRUE),
					str_contains($h, '<a href="'.\journal\OperationUi::url($this->getBankLine($hash)).'" target="_blank">fiche</a>'),
					$label.'le lien vers la fiche de l\'écriture'
				);

				// Par le modèle, comme l'écriture : la ligne libre du cas ferait douter les suivants
				\journal\Operation::model()->whereHash($hash)->delete();

			}

		}

	}

	/**
	 * L'écriture est le règlement : la facture s'enregistre « Pas encore payé », puis l'écriture se rattache. Au bout du
	 * chemin, le fournisseur est soldé et chaque compte n'a été mouvementé qu'une fois.
	 */
	public function testSettlementPath(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		foreach([Proof::INVOICE, Proof::CREDIT_NOTE] as $nature) {

			$balances = $this->getBalances();

			[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
			$amount = abs($eCashflow['amount']);
			$vat = round($amount - round($amount / 1.2, 2), 2);

			$hash = $this->createPiece($eCashflow, [[self::SUPPLIER, $amount]], $eThirdParty);

			$action = $this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat));
			$h = $this->getAlert($action);

			$this->assertTrue(str_contains($this->getText($h), match($nature) {
				Proof::INVOICE => 'enregistrez-la avec « Pas encore payé »',
				Proof::CREDIT_NOTE => 'enregistrez-le avec « Pas encore remboursé »',
			}), $nature.' : la page demande d\'enregistrer d\'abord la pièce, '.$this->getText($h));
			$this->assertFalse(str_contains($h, 'cashflow:attach'), $nature.' : sans bouton de rattachement');

			$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, self::SUPPLIER, vat: $vat));

			$this->assertEquals([], $this->getFails($action), $nature.' : la pièce s\'enregistre sans payeur, '.get_class($action));
			$this->assertEquals([2, TRUE, \bank\Cashflow::WAITING, 0], $this->getState($eProof, $eCashflow, $eThirdParty), $nature.' : l\'opération attend encore son écriture');

			$this->attachPiece($eCashflow, $hash, $nature.' : ');
			$this->assertPaidOnce($eProof, $eCashflow, $eThirdParty, $balances, $vat);

		}

	}

	/**
	 * L'achat est déjà au journal, dans l'écriture trouvée ou dans une facture lettrée avec elle : le bouton la rattache, la
	 * facture ne s'enregistre plus, et chaque compte n'a été mouvementé qu'une fois.
	 */
	public function testPurchasePath(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		foreach([Proof::INVOICE, Proof::CREDIT_NOTE] as $nature) {

			foreach([
				'l\'achat payé comptant' => [fn(array $charge, array $debt, array $settlement) => [$charge], TRUE, FALSE],
				// Au nom du fournisseur et sans lettre, elle passe pour une facture à régler (`\preaccounting\BankLib::getOpenInvoice()`) :
				// « Payé par » ne propose pas l'opération, et la page la refuse avant de chercher sa ligne de banque
				'la facture et son règlement dans la même écriture, sans tiers' => [fn(array $charge, array $debt, array $settlement) => [[...$charge, $debt, $settlement]], FALSE, FALSE],
				'la facture et son règlement lettrés dans la même écriture' => [fn(array $charge, array $debt, array $settlement) => [[...$charge, $debt, $settlement]], TRUE, TRUE],
				'la facture et son règlement lettrés ensemble' => [fn(array $charge, array $debt, array $settlement) => [[...$charge, $debt], [$settlement]], TRUE, TRUE],
			] as $name => [$getPieces, $isNamed, $isLettered]) {

				$label = $nature.', '.$name.' : ';
				$balances = $this->getBalances();

				[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
				$amount = abs($eCashflow['amount']);
				$vat = round($amount - round($amount / 1.2, 2), 2);

				$hashes = array_map(fn(array $lines) => $this->createPiece($eCashflow, $lines, $isNamed ? $eThirdParty : new \thirdParty\ThirdParty()), $getPieces(
					[[self::ACCOUNT_PURCHASE, round($amount - $vat, 2)], [self::VAT_DEDUCTIBLE, $vat]],
					[self::SUPPLIER, -$amount],
					[self::SUPPLIER, $amount]
				));

				if($isLettered) {
					$this->assertEquals(1, count(\journal\LetteringLib::letterSettled($this->getFinancialYear(), $hashes)), $label.'contrôle du décor, une seule lettre');
				}

				$isWritable = fn() => WritingLib::isWritable($this->getStructureFull(), WritingLib::getProof($eProof['id']), $this->getFinancialYear());
				$this->assertTrue($isWritable(), $label.'contrôle du décor, la pièce s\'enregistre encore');

				$h = $this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat)));

				preg_match('/<a href="([^"]*cashflow:attach[^"]*)"/', $h, $match);
				parse_str((string)parse_url(html_entity_decode($match[1] ?? ''), PHP_URL_QUERY), $input);
				unset($input['structure']);

				$action = $this->runPage('attach', 'GET', $input, 'bank/cashflow');
				$this->assertTrue($action instanceof \ViewAction, $label.'le bouton ouvre le rattachement, '.get_class($action));

				$action = $this->runPage('doAttach', 'POST', $input, 'bank/cashflow');
				$this->assertTrue($action instanceof \ReloadAction, $label.'l\'écriture se rattache, '.get_class($action).' '.json_encode($this->getFails($action)));

				$this->assertPaidOnce($eProof, $eCashflow, $eThirdParty, $balances, $vat);

				$this->assertFalse($isWritable(), $label.'la pièce ne s\'enregistre plus à côté de son achat');

			}

		}

	}

	/**
	 * Le cas indécis dit deux gestes sans en choisir un. L'achat avec une part privée contient déjà la facture : rattaché, il
	 * la remplace. L'écriture qui solde le fournisseur, à côté de la facture d'un autre, n'en contient que le règlement : la
	 * facture s'enregistre d'abord. Au bout de chacun, le fournisseur est soldé et la facture n'est comptée qu'une fois.
	 */
	public function testUnknownPath(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		foreach([Proof::INVOICE, Proof::CREDIT_NOTE] as $nature) {

			[$sign, $textPurchase, $textSettlement] = match($nature) {
				Proof::INVOICE => [1, 'Si elle contient déjà la facture, rattachez-la', 'Si elle n\'en contient que le règlement et que la facture n\'est pas encore au journal, enregistrez d\'abord la facture avec « Pas encore payé »'],
				Proof::CREDIT_NOTE => [-1, 'Si elle contient déjà l\'avoir, rattachez-la', 'Si elle n\'en contient que le remboursement et que l\'avoir n\'est pas encore au journal, enregistrez d\'abord l\'avoir avec « Pas encore remboursé »'],
			};

			// 6 € de l'achat, dont 1 € de TVA, sont à la charge de l'exploitant
			$label = $nature.', l\'achat avec une part privée : ';
			$balances = $this->getBalances();

			[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
			$amount = abs($eCashflow['amount']);
			$vat = round($amount - round($amount / 1.2, 2), 2);

			$hash = $this->createPiece($eCashflow, [
				[self::ACCOUNT_PURCHASE, round($amount - $vat - 5, 2)],
				[self::VAT_DEDUCTIBLE, round($vat - 1, 2)],
				['108', 6.0],
			]);

			$h = $this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat)));

			$this->assertTrue(str_contains($this->getText($h), $textPurchase), $label.'la page demande de rattacher l\'écriture, '.$this->getText($h));
			$this->assertFalse(str_contains($h, 'cashflow:attach'), $label.'sans bouton de rattachement');

			$this->attachPiece($eCashflow, $hash, $label);

			$this->assertPaidOnce($eProof, $eCashflow, $eThirdParty, $balances, round($vat - 1, 2), round($amount - $vat - 5, 2));
			$this->assertFalse(WritingLib::isWritable($this->getStructureFull(), WritingLib::getProof($eProof['id']), $this->getFinancialYear()), $label.'la pièce ne s\'enregistre plus à côté de son achat');

			$label = $nature.', le règlement à côté de la facture d\'un autre fournisseur : ';
			$balances = $this->getBalances();

			[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
			$eThirdPartyOther = $this->createThirdPartyByName('Autre fournisseur '.uniqid());
			$amount = abs($eCashflow['amount']);
			$vat = round($amount - round($amount / 1.2, 2), 2);

			$hash = $this->createPiece($eCashflow, [
				[self::ACCOUNT_PURCHASE, round($amount - $vat, 2)],
				[self::VAT_DEDUCTIBLE, $vat],
				[self::SUPPLIER, -$amount, $eThirdPartyOther],
				[self::SUPPLIER, $amount, $eThirdParty],
			]);

			$h = $this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat)));

			$this->assertTrue(str_contains($this->getText($h), $textSettlement), $label.'la page demande d\'enregistrer d\'abord la pièce, '.$this->getText($h));

			$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, self::SUPPLIER, vat: $vat));
			$this->assertEquals([], $this->getFails($action), $label.'la pièce s\'enregistre sans payeur, '.get_class($action));

			$this->attachPiece($eCashflow, $hash, $label);

			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération est traitée');
			$this->assertEquals([0.0, $sign * $amount], [$this->getDebt($eThirdParty), $this->getDebt($eThirdPartyOther)], $label.'le fournisseur est soldé, l\'autre reste dû');
			$this->assertEquals(
				[$sign * round(2 * ($amount - $vat), 2), $sign * round(2 * $vat, 2), -$sign * $amount],
				$this->getMoves($balances),
				$label.'la charge et la TVA des deux factures, et la banque une fois'
			);

		}

	}

	/**
	 * Le second geste laisse la facture due de ce que l'écriture n'a pas au compte du fournisseur. L'écran le dit quand la
	 * pièce est envoyée payée par l'opération, avec la TVA que l'écriture a déjà déduite, et demande de la solder par les
	 * comptes où cette différence est : chacun revient à zéro, le fournisseur aussi, et cette TVA ne reste pas à côté de
	 * celle de la facture.
	 * `\vat\SettlementLib::isCredit()` prend pour un avoir l'écriture qui crédite une charge ou un 238 : elle ne reprend rien
	 * au 44552. Au numéro de la facture, elle bascule la TVA en attente si la banque a tout payé, ou si un 238 la solde ;
	 * sinon la TVA attend toujours. Celle d'un avoir est reprise dès qu'il s'enregistre.
	 */
	public function testUnknownDue(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$waiting = \account\AccountSetting::VAT_BUY_PENDING_CLASS;

		foreach([$waiting, \account\AccountSetting::VAT_TO_REGULATE_CLASS, self::SUPPLIER_DEPOSIT, '471', '627', '238'] as $class) {
			if($this->requireAccount($class) === FALSE) {
				return;
			}
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		foreach([Proof::INVOICE => 1, Proof::CREDIT_NOTE => -1] as $nature => $sign) {

			[$textDue, $textVat] = match($nature) {
				Proof::INVOICE => ['la facture reste due de la différence', 'Vérifiez alors que la TVA de l\'écriture du {date} n\'est pas déduite une seconde fois'],
				Proof::CREDIT_NOTE => ['l\'avoir reste à rembourser de la différence', 'Vérifiez alors que la TVA de l\'écriture du {date} n\'est pas reprise une seconde fois'],
			};

			foreach([self::VAT_DEDUCTIBLE, $waiting] as $vatAccount) {

				foreach([TRUE, FALSE] as $isNumbered) {

					// Les lignes où est la différence, la bascule attendue au numéro de la facture, et la TVA que l'écran fait vérifier
					foreach([
						'acompte' => [fn(float $amount, float $vat) => [[self::SUPPLIER_DEPOSIT, $amount]], FALSE, FALSE],
						'acompte hors taxe et sa TVA' => [fn(float $amount, float $vat) => [[self::SUPPLIER_DEPOSIT, round($amount - $vat, 2)], [self::VAT_DEDUCTIBLE, $vat]], FALSE, TRUE],
						// Ce que le journal écrit quand la ligne de l'acompte a son taux (`\journal\OperationLib::manageDeposit()`)
						'acompte saisi avec son taux' => [fn(float $amount, float $vat) => [[self::SUPPLIER_DEPOSIT, $amount], [self::VAT_DEDUCTIBLE, $vat], [\account\AccountSetting::VAT_TO_REGULATE_CLASS, -$vat]], FALSE, TRUE],
						'attente' => [fn(float $amount, float $vat) => [['471', $amount]], FALSE, FALSE],
						'règlement et frais' => [fn(float $amount, float $vat) => [['627', 10.0]], TRUE, FALSE],
						// La facture reste au 401, une immobilisation demanderait sa fiche : le 404 se lit de même
						'acompte sur immobilisation' => [fn(float $amount, float $vat) => [['238', $amount]], TRUE, FALSE],
						'acompte sur immobilisation hors taxe et sa TVA' => [fn(float $amount, float $vat) => [['238', round($amount - $vat, 2)], [self::VAT_DEDUCTIBLE, $vat]], TRUE, TRUE],
					] as $name => [$getLines, $isFlipped, $isVatDeducted]) {

						$label = $nature.', TVA au '.$vatAccount.', '.($isNumbered ? 'au numéro de la pièce' : 'sans numéro').', '.$name.' : ';

						[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
						$document = $isNumbered ? 'FR-'.$eThirdParty['id'] : '';

						$amount = abs($eCashflow['amount']);
						$vat = round($amount - round($amount / 1.2, 2), 2);
						$lines = $getLines($amount, $vat);
						$due = round(array_sum(array_column($lines, 1)), 2);
						$settled = round($amount - $due, 2);

						// Le 4458 par son compte entier : le 44586 et le 44589 commencent comme lui
						$classesSettled = array_map(
							fn(string $class) => ($class === \account\AccountSetting::VAT_TO_REGULATE_CLASS) ? \account\AccountLabelLib::pad($class) : $class,
							array_values(array_diff(array_column($lines, 0), [self::VAT_DEDUCTIBLE]))
						);
						$classes = [...$classesSettled, self::VAT_DEDUCTIBLE, $waiting, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, '6', '512'];
						$balances = $this->getBalances($classes);

						$hash = $this->createPiece($eCashflow, ($settled === 0.0) ? $lines : [...$lines, [self::SUPPLIER, $settled]], $eThirdParty);

						// Par le modèle, comme l'écriture : le numéro que la saisie poserait
						if($isNumbered) {
							\journal\Operation::model()->whereHash($hash)->update(['document' => $document]);
						}

						$text = $this->getText($this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat, vatAccount: $vatAccount, document: $document))));

						$this->assertEquals([TRUE, $isVatDeducted], [str_contains($text, $textDue), str_contains($text, str_replace('{date}', \util\DateUi::numeric($eCashflow['date']), $textVat))], $label.'ce que l\'écran dit de la différence et de la TVA, '.$text);

						$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, self::SUPPLIER, vat: $vat, vatAccount: $vatAccount, document: $document));
						$this->assertEquals([], $this->getFails($action), $label.'la pièce s\'enregistre sans payeur, '.get_class($action));

						$this->attachPiece($eCashflow, $hash, $label);
						$this->assertEquals($sign * $due, $this->getDebt($eThirdParty), $label.'contrôle du décor, la pièce reste due de la différence');

						$this->createByHand([
							[self::SUPPLIER, $sign * $due],
							...array_map(fn(array $line) => [$line[0], -$sign * $line[1]], $lines),
						], $eThirdParty, $document, $label);

						$isDeducted = ($vatAccount === self::VAT_DEDUCTIBLE);

						[$vatDeducted, $vatWaiting, $vatReversed] = match($nature) {
							Proof::INVOICE => ($isDeducted or ($isFlipped and $isNumbered)) ? [$vat, 0.0, 0.0] : [0.0, $vat, 0.0],
							Proof::CREDIT_NOTE => $isDeducted ? [-$vat, 0.0, 0.0] : [0.0, 0.0, -$vat],
						};

						$this->assertEquals(0.0, $this->getDebt($eThirdParty), $label.'le fournisseur est soldé');
						$this->assertEquals(
							[...array_fill(0, count($classesSettled), 0.0), $vatDeducted, $vatWaiting, $vatReversed, $sign * round($amount - $vat, 2), -$sign * $amount],
							$this->getMoves($balances, $classes),
							$label.implode(', ', $classesSettled).' à zéro, la TVA au 44566, au 44589 et au 44552, la charge et la banque'
						);

					}

				}

			}

		}

	}

	/**
	 * La facture est déjà au journal sans que `\preaccounting\BankLib::getOpenInvoice()` la voie : dans un exercice clos dont
	 * l'ouverture reporte le 401 en une ligne sans tiers, ou au 401 sans tiers ni lettre. L'écran ne peut pas le savoir et dit
	 * les deux gestes. Celui de ce cas, rattacher seulement l'écriture, ne compte rien une seconde fois.
	 */
	public function testAlreadyWrittenPath(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		$classes = [...self::BALANCE_CLASSES, self::SUPPLIER];

		foreach([Proof::INVOICE, Proof::CREDIT_NOTE] as $nature) {

			[$sign, $text] = match($nature) {
				Proof::INVOICE => [1, 'Si la facture est déjà au journal, ou comprise dans votre bilan d\'ouverture, rattachez seulement l\'écriture.'],
				Proof::CREDIT_NOTE => [-1, 'Si l\'avoir est déjà au journal, ou compris dans votre bilan d\'ouverture, rattachez seulement l\'écriture.'],
			};

			foreach(['dans un exercice clos' => TRUE, 'au 401 sans tiers' => FALSE] as $name => $isClosed) {

				$label = $nature.', '.$name.' : ';

				$eFinancialYear = $isClosed ? $this->openPrevious() : $this->getFinancialYear();

				[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, $isClosed ? $eFinancialYear['endDate'] : NULL, $nature);
				$amount = abs($eCashflow['amount']);
				$vat = round($amount - round($amount / 1.2, 2), 2);

				$balances = $this->getBalances($classes);

				$hash = $this->createPiece($eCashflow, [[self::ACCOUNT_PURCHASE, round($amount - $vat, 2)], [self::VAT_DEDUCTIBLE, $vat], [self::SUPPLIER, -$amount]], $isClosed ? $eThirdParty : new \thirdParty\ThirdParty());

				if($isClosed) {

					// Par le modèle, comme l'écriture : l'exercice clos ne se saisit plus, et seule compte la ligne que son ouverture reporte
					\journal\Operation::model()->whereHash($hash)->update(['financialYear' => $eFinancialYear, 'date' => $eFinancialYear['endDate'], 'occurredAt' => $eFinancialYear['endDate']]);
					\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE]);
					\financialYear\FinancialYearLib::deleteCache($this->eStructure);

					$balances = $this->getBalances($classes);

					$hashOpening = $this->createPiece($eCashflow, [[self::SUPPLIER, -$amount], ['110', $amount]]);
					\journal\Operation::model()->whereHash($hashOpening)->update(['date' => $this->getFinancialYear()['startDate'], 'occurredAt' => $this->getFinancialYear()['startDate'], 'isOpening' => TRUE]);

				}

				$hash = $this->createPiece($eCashflow, [[self::SUPPLIER, $amount]], $isClosed ? $eThirdParty : new \thirdParty\ThirdParty());

				$h = $this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat)));

				$this->assertTrue(str_contains($this->getText($h), $text), $label.'la page dit le geste de ce cas, '.$this->getText($h));
				$this->assertFalse(str_contains($h, 'cashflow:attach'), $label.'sans bouton de rattachement');

				$this->attachPiece($eCashflow, $hash, $label);

				$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.'l\'opération est traitée');
				$this->assertEquals(
					[$isClosed ? 0.0 : $sign * round($amount - $vat, 2), $isClosed ? 0.0 : $sign * $vat, -$sign * $amount, 0.0],
					$this->getMoves($balances, $classes),
					$label.'la charge et la TVA de la facture déjà au journal, la banque une fois, et le 401 à zéro'
				);
				$this->assertFalse(WritingLib::isWritable($this->getStructureFull(), WritingLib::getProof($eProof['id']), $this->getFinancialYear()), $label.'la pièce ne s\'enregistre plus à côté');

			}

		}

	}

	/** L'écran ne parle d'une TVA absente que si la pièce en a une et que la structure la déduit à la date de l'opération. */
	public function testVatMissing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		// L'opération a plusieurs jours : celle du jour ne dirait pas laquelle des deux dates est lue
		$date = date('Y-m-d', strtotime(\Clock::date().' - 7 days'));
		$dateBefore = date('Y-m-d', strtotime($date.' - 1 day'));
		$dateAfter = date('Y-m-d', strtotime($date.' + 1 day'));

		foreach([\bank\Cashflow::DEBIT => 1, \bank\Cashflow::CREDIT => -1] as $type => $sign) {

			$amount = round(6 * mt_rand(300000, 900000) / 100, 2);
			$vat = round($amount / 6, 2);

			$eCashflow = $this->createBankCashflow($type, -$sign * $amount, 'Opération du justificatif', $date);
			$this->createPiece($eCashflow, [[self::ACCOUNT_PURCHASE, $amount]]);

			$vatByRate = [['rate' => 20, 'base' => $sign * round($amount - $vat, 2), 'amount' => $sign * $vat]];

			// La TVA lue, la redevabilité du jour, son historique, et ce que l'écran en dit
			foreach([
				'TVA lue' => [$vatByRate, TRUE, [], TRUE],
				'TVA pas lue' => [NULL, TRUE, [], FALSE],
				'aucun taux' => [[], TRUE, [], FALSE],
				'TVA à zéro' => [[['rate' => 0, 'base' => $sign * $amount, 'amount' => 0.0]], TRUE, [], FALSE],
				'non redevable' => [$vatByRate, FALSE, [], FALSE],
				'redevable depuis la veille' => [$vatByRate, TRUE, [[$dateBefore, TRUE]], TRUE],
				'redevable au lendemain' => [$vatByRate, TRUE, [[$dateBefore, FALSE], [$dateAfter, TRUE]], FALSE],
				'plus redevable au lendemain' => [$vatByRate, FALSE, [[$dateBefore, TRUE], [$dateAfter, FALSE]], TRUE],
			] as $name => [$vatRead, $hasVat, $history, $isMissing]) {

				$this->setStructureHasVat($hasVat);

				foreach($history as [$effectiveAt, $hasVatThen]) {

					$eConfigurationHistory = new \structure\ConfigurationHistory([
						'structure' => $this->eStructure,
						'field' => 'hasVat',
						'value' => ['hasVat' => $hasVatThen],
						'effectiveAt' => $effectiveAt,
					]);

					\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

				}

				\structure\ConfigurationLib::forget($this->eStructure);

				$fw = new \FailWatch();
				$alerts = \bank\WritingAlertLib::checkProof($this->getStructureFull(), new \Collection([$eCashflow['id'] => $eCashflow]), new Proof([
					'nature' => ($type === \bank\Cashflow::DEBIT) ? Proof::INVOICE : Proof::CREDIT_NOTE,
					'thirdParty' => new \thirdParty\ThirdParty(),
					'vatByRate' => $vatRead,
				]), []);

				$this->assertEquals([[\bank\WritingAlertLib::PIECE_PURCHASE], [$isMissing]], [array_column($alerts, 'piece'), array_column($alerts, 'isVatMissing')], $type.', '.$name.' : l\'achat, et la TVA absente');

			}

		}

	}

	/**
	 * L'achat est au journal sans sa TVA : le bouton reste, et l'écran demande de corriger l'écriture avant, ou d'enregistrer
	 * une écriture de correction si elle est validée. L'écran ne voit pas cette correction : la structure qui revient au
	 * justificatif y relit la même phrase, qui écarte la TVA déjà déduite. Une fois l'écriture rattachée, la charge est hors
	 * taxe, la TVA déduite une seule fois, et la facture ne s'enregistre plus.
	 *
	 * La TVA d'un avoir se rend au 44552, que la déclaration porte en ligne 15 de la CA3 (case 0600). Au 44566 et sans taux,
	 * aucune ligne ne la compterait.
	 */
	public function testVatMissingPath(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		foreach([Proof::INVOICE => 1, Proof::CREDIT_NOTE => -1] as $nature => $sign) {

			$text = match($nature) {
				Proof::INVOICE => 'L\'écriture du {date} ne déduit aucune TVA. Si celle de la facture est déductible et n\'est pas déjà déduite par une autre écriture, corrigez l\'écriture au journal avant de la rattacher ou, si elle n\'est plus modifiable, enregistrez une écriture de correction.',
				Proof::CREDIT_NOTE => 'L\'écriture du {date} ne reprend aucune TVA. Si celle de l\'avoir est à reprendre et n\'est pas déjà reprise par une autre écriture, corrigez l\'écriture au journal avant de la rattacher ou, si elle n\'est plus modifiable, enregistrez une écriture de correction.',
			};

			foreach(['modifiable' => FALSE, 'validée' => TRUE] as $name => $isValidated) {

				$label = $nature.', écriture '.$name.' : ';
				$balances = $this->getBalances();
				$vatReversal = $this->getVatReversal();

				[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE, nature: $nature);
				$amount = abs($eCashflow['amount']);
				$vat = round($amount - round($amount / 1.2, 2), 2);

				$hash = $this->createPiece($eCashflow, [[self::ACCOUNT_PURCHASE, $amount]]);

				if($isValidated) {
					$this->freeze($hash);
				}

				$getAlert = fn() => $this->getAlert($this->runPageRolledBack('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, vat: $vat)));
				$h = $getAlert();

				$this->assertEquals([TRUE, TRUE], [str_contains($this->getText($h), str_replace('{date}', \util\DateUi::numeric($eCashflow['date']), $text)), str_contains($h, 'cashflow:attach')], $label.'la TVA absente, et le bouton, '.$this->getText($h));

				if($isValidated) {

					$vatAccount = match($nature) {
						Proof::INVOICE => self::VAT_DEDUCTIBLE,
						Proof::CREDIT_NOTE => \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS,
					};
					$vatReversed = match($nature) {
						Proof::INVOICE => 0.0,
						Proof::CREDIT_NOTE => $vat,
					};

					$this->createByHand([[$vatAccount, $sign * $vat], [self::ACCOUNT_PURCHASE, -$sign * $vat]], $eThirdParty, '', $label);
					$this->assertEquals($vatReversed, round($this->getVatReversal() - $vatReversal, 2), $label.'la case 0600 de la CA3 ne porte que la TVA de l\'avoir');

					$h = $getAlert();

					$this->assertEquals([TRUE, TRUE], [str_contains($this->getText($h), str_replace('{date}', \util\DateUi::numeric($eCashflow['date']), $text)), str_contains($h, 'cashflow:attach')], $label.'de retour au justificatif après la correction, la même phrase, et le bouton, '.$this->getText($h));

				} else {

					$this->correctVat($hash, $vat, $label);
					$h = $getAlert();

					$this->assertEquals([FALSE, TRUE], [str_contains($this->getText($h), 'aucune TVA'), str_contains($h, 'cashflow:attach')], $label.'corrigée, plus rien sur la TVA, et le bouton, '.$this->getText($h));

				}

				$this->attachPiece($eCashflow, $hash, $label);

				$this->assertPaidOnce($eProof, $eCashflow, $eThirdParty, $balances, $vat);
				$this->assertFalse(WritingLib::isWritable($this->getStructureFull(), WritingLib::getProof($eProof['id']), $this->getFinancialYear()), $label.'la pièce ne s\'enregistre plus à côté de son achat');

			}

		}

	}

	/** La facture seule n'écrit rien en banque : la ligne déjà au journal ne la concerne pas. */
	public function testUnpaid(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();
		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::ACCRUAL, TRUE);

		[$eProof, $eCashflow, $eThirdParty] = $this->createAttached(TRUE);
		$this->createSettlement($eCashflow);

		$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, self::SUPPLIER));

		$this->assertTrue($action instanceof \ViewAction === FALSE and $this->getFails($action) === [], '« Pas encore payé » s\'enregistre sans question, '.get_class($action).' '.json_encode($this->getFails($action)));
		$this->assertEquals([1, TRUE, \bank\Cashflow::WAITING, 0], $this->getState($eProof, $eCashflow, $eThirdParty), 'la facture seule est écrite');

	}

	public function testCash(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connectAuthor();

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setRegime(\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH, $hasVat);
			$label = $hasVat ? 'assujettie' : 'non assujettie';

			[$eProof, $eCashflow, $eThirdParty] = $this->createAttached($hasVat);
			$this->createSettlement($eCashflow, self::ACCOUNT_PURCHASE);

			$action = $this->runPage('doCreate', 'POST', $this->getJournalInput($eProof, $eThirdParty, WritingLib::CASHFLOW, withSupplier: FALSE));

			$this->assertTrue($action instanceof \ViewAction === FALSE and $this->getFails($action) === [], $label.' : en trésorerie, la page enregistre sans question, '.get_class($action).' '.json_encode($this->getFails($action)));
			$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $label.' : l\'opération est traitée');

		}

	}

	/** Le règlement saisi à la main avec sa ligne de banque, que rien ne relie à l'opération : la clé de cette ligne. */
	private function createSettlement(\bank\Cashflow $eCashflow, string $class = self::SUPPLIER): string {

		return $this->getKey($this->createPiece($eCashflow, [[$class, abs($eCashflow['amount'])]]));

	}

	/**
	 * Une écriture saisie à la main, que rien ne relie à l'opération, avec la ligne de banque qui l'équilibre s'il en faut
	 * une : son groupe.
	 *
	 * @param list<array{0: string, 1: float, 2?: \thirdParty\ThirdParty}> $lines Compte, montant, positif dans le sens de l'achat : au débit face à une sortie d'argent, et tiers, celui de l'écriture par défaut
	 */
	private function createPiece(\bank\Cashflow $eCashflow, array $lines, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty()): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$sign = match($eCashflow['type']) {
			\bank\Cashflow::DEBIT => 1,
			\bank\Cashflow::CREDIT => -1,
		};

		$total = round(array_sum(array_column($lines, 1)), 2);

		if($total !== 0.0) {
			$lines[] = [\account\AccountSetting::BANK_ACCOUNT_CLASS, -$total];
		}

		foreach($lines as $line) {

			[$class, $amount] = $line;

			// Sans OperationLib, comme createOperationGroup() : seul compte un groupe d'écritures équilibrées, à plusieurs montants
			$eOperation = new \journal\Operation([
				'financialYear' => $this->getFinancialYear(),
				'journalCode' => $this->getJournalCode(-1.0),
				'hash' => $hash,
				'accountNumber' => (string)$class,
				'accountLabel' => \account\AccountLabelLib::pad((string)$class),
				'thirdParty' => $line[2] ?? $eThirdParty,
				'date' => $eCashflow['date'],
				'occurredAt' => $eCashflow['date'],
				'description' => 'Écriture saisie à la main',
				'amount' => abs($amount),
				'type' => ($sign * $amount > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	/** La ligne que createPiece() ajoute au compte de la banque, et non celle d'une autre banque. */
	private function getBankLine(string $hash): \journal\Operation {

		return \journal\Operation::model()
			->select('id')
			->whereHash($hash)
			->whereAccountLabel(\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS))
			->get();

	}

	private function getKey(string $hash): string {
		return \bank\WritingAlertLib::getKey(\bank\WritingAlertLib::BANK_LINE, $this->getBankLine($hash));
	}

	/** Les cases que la page répond, telles que l'écran les montre, vides si elle a répondu autre chose. */
	private function getAlert(\Action $action): string {

		if($this->assertTrue($action instanceof \ViewAction, 'la page répond par la case, '.get_class($action).' '.json_encode($this->getFails($action))) === FALSE) {
			return '';
		}

		return new \bank\CashflowUi()->getAllocateAlert(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->writingAlerts);

	}

	private function getText(string $h): string {
		return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<div', '<li', '</ul>'], [' <div', ' <li', '</ul> '], $h)))));
	}

	/** @return list<float> Le solde débiteur au journal de chaque compte de `$classes`, par défaut les charges, la TVA et la banque */
	private function getBalances(array $classes = self::BALANCE_CLASSES): array {

		return array_map(fn(string $class) => round(\journal\Operation::model()
			->whereAccountLabel('LIKE', $class.'%')
			->getValue(new \Sql('COALESCE(SUM(IF(type = "debit", amount, -amount)), 0)', 'float')), 2), $classes);

	}

	/** @return list<float> Ce dont ces comptes ont bougé depuis `$balances` */
	private function getMoves(array $balances, array $classes = self::BALANCE_CLASSES): array {
		return array_map(fn(float $after, float $before) => round($after - $before, 2), $this->getBalances($classes), $balances);
	}

	/**
	 * L'écriture que la structure saisit elle-même au journal, sans la banque.
	 *
	 * @param list<array{string, float}> $lines Compte, montant, positif au débit
	 */
	private function createByHand(array $lines, \thirdParty\ThirdParty $eThirdParty, string $document, string $label): void {

		$input = [
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)\journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
		];

		foreach($lines as $index => [$class, $amount]) {

			$input['date'][$index] = \Clock::date();
			$input['accountNumber'][$index] = $class;
			$input['accountLabel'][$index] = ($class === self::SUPPLIER) ? $eThirdParty->getSupplierAccountLabel() : \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Solde de la pièce';
			$input['document'][$index] = $document;
			$input['thirdParty'][$index] = (string)$eThirdParty['id'];
			$input['type'][$index] = ($amount > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
			$input['amount'][$index] = (string)abs($amount);
			$input['vatRate'][$index] = '0';
			$input['vatValue'][$index] = '0';
			$input['vatRule'][$index] = \account\AccountLabelLib::isFromClasses($class, [self::VAT_DEDUCTIBLE, \account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS]) ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_HC;

		}

		$action = $this->runPage('doCreate', 'POST', $input);

		$this->assertEquals([], $this->getFails($action), $label.'l\'écriture qui reste à passer s\'enregistre, '.get_class($action));

	}

	/** La TVA antérieurement déduite à reverser, telle que la CA3 de l'exercice la porte (ligne 15, case 0600). */
	private function getVatReversal(): float {

		$eFinancialYear = $this->getFinancialYear();
		$search = new \Search(['minDate' => $eFinancialYear['startDate'], 'maxDate' => $eFinancialYear['endDate'], 'financialYear' => new \financialYear\FinancialYear()]);

		return \vat\Ca3_2026Lib::compute(\vat\VatLib::getContext($this->getStructureFull(), $eFinancialYear, $search, 2), [], 2)['0600'];

	}

	/** Sans le verrouillage du journal, qui numéroterait tout ce qui précède : seul compte ici l'état figé. */
	private function freeze(string $hash): void {

		$number = 900000;

		foreach(\journal\Operation::model()->select('id')->whereHash($hash)->getCollection() as $eOperation) {
			\journal\Operation::model()->update($eOperation, ['number' => ++$number]);
		}

	}

	/** L'écriture corrigée au journal : sa charge hors taxe, et sa TVA à 20 %, que la page met au 44566. */
	private function correctVat(string $hash, float $vat, string $label): void {

		$input = [
			'hash' => $hash,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'cashflow' => '',
		];

		$cOperation = \journal\Operation::model()
			->select(['id', 'date', 'accountNumber', 'accountLabel', 'description', 'type', 'amount'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$index = 0;

		foreach($cOperation as $eOperation) {

			$isCharge = \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::CHARGE_ACCOUNT_CLASS);

			foreach([
				'id' => $eOperation['id'], 'date' => $eOperation['date'], 'accountNumber' => $eOperation['accountNumber'], 'accountLabel' => $eOperation['accountLabel'],
				'description' => $eOperation['description'], 'document' => '', 'thirdParty' => '', 'type' => $eOperation['type'],
				'amount' => $isCharge ? round($eOperation['amount'] - $vat, 2) : $eOperation['amount'],
				'vatRate' => $isCharge ? 20 : 0, 'vatValue' => $isCharge ? $vat : 0,
				'vatRule' => $isCharge ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_HC,
			] as $property => $value) {
				$input[$property][$index] = (string)$value;
			}

			$index++;

		}

		$action = $this->runPage('doUpdate', 'POST', $input);

		$this->assertEquals([], $this->getFails($action), $label.'l\'écriture se corrige au journal, '.get_class($action));

	}

	/** Le rattachement que le panneau de l'opération poste, une fois l'écriture choisie. */
	private function attachPiece(\bank\Cashflow $eCashflow, string $hash, string $label): void {

		$action = $this->runPage('doAttach', 'POST', ['id' => (string)$eCashflow['id'], 'operations' => [(string)$this->getBankLine($hash)['id']]], 'bank/cashflow');

		$this->assertTrue($action instanceof \ReloadAction, $label.'l\'écriture se rattache, '.get_class($action).' '.json_encode($this->getFails($action)));

	}

	/**
	 * L'opération est traitée, le fournisseur soldé, et la charge, la TVA et la banque n'ont bougé qu'une fois depuis
	 * `$balances`. La charge est le reste du montant, sauf `$charge` quand une part n'en est pas une.
	 */
	private function assertPaidOnce(Proof $eProof, \bank\Cashflow $eCashflow, \thirdParty\ThirdParty $eThirdParty, array $balances, float $vat, ?float $charge = NULL): void {

		$sign = match($eProof['nature']) {
			Proof::INVOICE => 1,
			Proof::CREDIT_NOTE => -1,
		};

		$amount = abs($eCashflow['amount']);
		$charge ??= round($amount - $vat, 2);

		$this->assertEquals(\bank\Cashflow::ALLOCATED, \bank\CashflowLib::getById($eCashflow['id'])['status'], $eProof['nature'].' : l\'opération est traitée');
		$this->assertEquals(0.0, $this->getDebt($eThirdParty), $eProof['nature'].' : le fournisseur est soldé');
		$this->assertEquals([$sign * $charge, $sign * $vat, -$sign * $amount], $this->getMoves($balances), $eProof['nature'].' : la charge, la TVA et la banque, une fois chacune');

	}

	/**
	 * Le corps que la fiche poste : la charge, puis le compte du fournisseur, sans la banque, que la page ajoute elle-même.
	 * Avec `$vat`, la charge est hors taxe et porte sa TVA à 20 %, que la page met au 44566. À un autre compte `$vatAccount`,
	 * la TVA est une ligne de la grille.
	 */
	private function getJournalInput(Proof $eProof, \thirdParty\ThirdParty $eThirdParty, string $paidBy, array $chosen = [], bool $withSupplier = TRUE, float $vat = 0.0, string $vatAccount = self::VAT_DEDUCTIBLE, string $document = ''): array {

		$eProofRead = WritingLib::getProof($eProof['id']);

		[$side, $sideSupplier] = match($eProof['nature']) {
			Proof::INVOICE => [\journal\Operation::DEBIT, \journal\Operation::CREDIT],
			Proof::CREDIT_NOTE => [\journal\Operation::CREDIT, \journal\Operation::DEBIT],
		};

		$amount = abs($eProofRead['amount']);
		$isVatLine = ($vatAccount !== self::VAT_DEDUCTIBLE);

		// Celle d'un exercice clos n'est pas reprise (`ProofUi::getWritingDateWarning()`) : la structure saisit celle du jour
		$date = ($eProofRead['date'] < $this->getFinancialYear()['startDate']) ? \Clock::date() : $eProofRead['date'];

		$lines = [[self::ACCOUNT_PURCHASE, \account\AccountLabelLib::pad(self::ACCOUNT_PURCHASE), $side, '', round($amount - $vat, 2)]];

		if($isVatLine) {
			$lines[] = [$vatAccount, \account\AccountLabelLib::pad($vatAccount), $side, '', $vat];
		}

		if($withSupplier) {
			$lines[] = [self::SUPPLIER, $eThirdParty->getSupplierAccountLabel(), $sideSupplier, (string)$eThirdParty['id'], $amount];
		}

		$input = [
			'proof' => (string)$eProof['id'],
			'paidBy' => $paidBy,
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'writingAlert' => $chosen,
		];

		foreach($lines as $index => [$accountNumber, $accountLabel, $type, $thirdParty, $amountLine]) {
			$input['date'][$index] = $date;
			$input['accountNumber'][$index] = $accountNumber;
			$input['accountLabel'][$index] = $accountLabel;
			$input['description'][$index] = 'Facture';
			$input['document'][$index] = $document;
			$input['thirdParty'][$index] = $thirdParty;
			$input['type'][$index] = $type;
			$input['amount'][$index] = (string)$amountLine;
			$input['vatRate'][$index] = ($index === 0 and $vat > 0.0) ? '20' : '0';
			$input['vatValue'][$index] = ($index === 0 and $isVatLine === FALSE) ? (string)$vat : '0';

			if($isVatLine) {
				$input['vatRule'][$index] = \journal\Operation::VAT_HC;
			}
		}

		return $input;

	}

	/** @return array{int, bool, string, int} Les lignes du fournisseur, le justificatif porté par une écriture, le statut de l'opération et ses lignes */
	private function getState(Proof $eProof, \bank\Cashflow $eCashflow, \thirdParty\ThirdParty $eThirdParty): array {

		return [
			\journal\Operation::model()
				->whereThirdParty($eThirdParty)
				->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASSES))
				->count(),
			Operation::model()->whereProof($eProof)->exists(),
			\bank\CashflowLib::getById($eCashflow['id'])['status'],
			\journal\OperationCashflow::model()->whereCashflow($eCashflow)->count(),
		];

	}

}
?>

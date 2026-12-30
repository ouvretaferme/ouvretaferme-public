<?php
namespace journal;

class AlertUi {

	public static function getError(string $fqn, array $options): mixed {

		// Ces refus parlent de l'année que l'écran affiche, y compris quand build() passe l'élément
		// refusé : la tenue se lit sur l'année que StructureLib::load() pose sur la structure connectée.
		return match($fqn) {

			'Operation::accountNumber.notExists' => s("Ce compte n'existe pas dans le plan comptable."),
			'Operation::accountNumber.cashReceipts' => s("Ce compte n'a pas sa place au livre des recettes. Choisissez un compte de recette, de dépense, d'investissement, d'apport, d'emprunt, de TVA payée ou remboursée, ou de somme encaissée pour quelqu'un d'autre."),
			'Operation::vatRule.cashReceipts' => s("Cette règle de TVA ne va pas avec le sens de l'écriture. Choisissez une des règles que propose la liste."),
			'Operation::vatRule.cashReceiptsVat' => s("Un paiement ou un remboursement de TVA n'a pas de TVA. Choisissez la règle « Hors champ d'application de la TVA »."),
			'Operation::accountNumber.chosen' => s("Choisissez un compte dans la liste."),
			'Operation::accountNumber.breakdown' => s("Au plan comptable agricole, choisissez un compte de 7011 à 7014 ou une de leurs subdivisions plutôt que 701."),
			'Operation::accountLabel.check', 'Operation::accountLabel.pad' => s("Sélectionnez un numéro de compte proposé."),
			'Operation::asset.notFound' => s("L'immobilisation sélectionnée n'existe pas."),
			'Operation::asset.cashReceipts' => s("Au livre des recettes, vous ne pouvez rattacher à une immobilisation que l'achat du bien, à son compte d'immobilisation, et le produit de sa cession, au compte {value} ou {financial}.", ['value' => \account\AccountSetting::PRODUCT_ASSET_VALUE_CLASS, 'financial' => \account\AccountSetting::PRODUCT_FINANCIAL_ASSET_VALUE_CLASS]),
			'Operation::asset.alreadySold' => s("La vente de cette immobilisation est déjà enregistrée au journal."),
			'Operation::asset.saleOnDelivery' => s("La TVA de cette vente est due à sa date de cession, enregistrez la vente depuis la fiche de l'immobilisation."),
			'Operation::asset.settlement' => s("Choisissez une cession de ce tiers qui n'est pas encore réglée et dont la TVA est due à l'encaissement."),

			'Operation::allocate.noOperation' => s("Aucune écriture n'est enregistrée. Saisissez au moins une écriture."),
			'Operation::allocate.unbalanced' => fn(float $gap) => s("Il reste un écart de {value} entre les débits et les crédits. Ajoutez la contrepartie, ou saisissez l'écriture depuis son opération bancaire.", \util\TextUi::money($gap)),
			'Operation::allocate.unbalancedIncreased' => fn(float $before, float $after) => s("Cette modification fait passer l'écart entre les débits et les crédits de {before} à {after}. Ajoutez la contrepartie qui manque.", ['before' => \util\TextUi::money($before), 'after' => \util\TextUi::money($after)]),
			'Operation::changed' => s("Ces écritures ont changé depuis l'ouverture de la page. Rechargez-la, puis recommencez."),
			'Operation::merge.gone' => s("Ces écritures ont changé depuis l'ouverture de la page. Rechargez le livre-journal."),
			'Operation::merge.validated' => s("Une de ces écritures est validée, vous ne pouvez plus la regrouper."),
			'Operation::merge.vatDeclaration' => s("Une de ces écritures est dans une déclaration de TVA, vous ne pouvez plus la regrouper."),
			'Operation::merge.financialYear' => s("L'exercice de ces écritures est clos, vous ne pouvez plus les regrouper."),
			'Operation::merge.fecImport' => s("Une de ces écritures vient d'un FEC. Gardez les deux groupes tels que le fichier les donne."),
			'Operation::merge.origin' => s("Une de ces écritures n'a pas été saisie au livre-journal. Corrigez-la là où vous l'avez enregistrée, par exemple dans un cahier de caisse ou un rapprochement."),
			'Operation::merge.opening' => s("Une seule de ces écritures fait partie du bilan d'ouverture. Vous ne pouvez pas la regrouper avec une écriture de l'exercice."),
			'Operation::merge.groups' => s("Vous ne pouvez regrouper que {value} groupes d'écritures à la fois.", JournalSetting::MERGE_GROUPS_MAX),
			'Operation::merge.date' => s("Ces écritures n'ont pas la même date. Vous ne pouvez regrouper que des écritures du même jour."),
			'Operation::merge.dateFinancialYear' => s("Ces écritures ne sont pas dans le même exercice, vous ne pouvez pas les regrouper."),
			'Operation::merge.dateTreasury' => fn(int $nPayment) => match($nPayment) {
				0 => s("Ces écritures n'ont pas la même date, et aucune n'est en banque ou en caisse. Choisissez un achat ou une vente, et son règlement."),
				1 => s("Le règlement est enregistré à plusieurs dates. Mettez toutes ses écritures à la même date, puis regroupez-les avec l'achat ou la vente."),
				2 => s("Ces écritures n'ont pas la même date, et chaque groupe a une écriture de banque ou de caisse. Vous ne pouvez pas les regrouper."),
			},
			'Operation::merge.dateGroup' => s("L'achat ou la vente est enregistré à plusieurs dates. Mettez toutes ses écritures à la même date, puis regroupez-les avec le règlement."),
			'Operation::merge.dateAccount' => fn(string $accountLabel) => s("Vous ne pouvez pas regrouper l'écriture au compte {value} avec un règlement d'une autre date.", '<b>'.encode($accountLabel).'</b>'),
			'Operation::merge.dateLettering' => s("Une de ces écritures est lettrée. Vous ne pouvez pas la regrouper avec une écriture d'une autre date."),
			'Operation::merge.dateValidated' => fn(string $lastValidation, string $paymentDate) => s("Cet exercice a des écritures validées jusqu'au {lastValidation}. Vous ne pouvez pas regrouper le règlement du {paymentDate} avec une écriture d'une autre date.", ['lastValidation' => \util\DateUi::numeric($lastValidation), 'paymentDate' => \util\DateUi::numeric($paymentDate)]),
			'Operation::merge.dateVatDeclared' => fn(string $from, string $to) => s("La déclaration de TVA du {from} au {to} est déposée. Vous ne pouvez pas regrouper une écriture de cette période avec une écriture d'une autre date.", ['from' => \util\DateUi::numeric($from), 'to' => \util\DateUi::numeric($to)]),
			'Operation::merge.dateVatDeducted' => fn(string $from, string $to) => s("Vous avez déjà déduit la TVA de cette facture électronique dans la déclaration du {from} au {to}. L'achat ne peut plus changer de période de TVA.", ['from' => \util\DateUi::numeric($from), 'to' => \util\DateUi::numeric($to)]),
			'Operation::merge.dateVatPeriod' => fn(string $date, string $paymentDate) => s("Le {date} et le {paymentDate} sont dans deux périodes de TVA. Vous ne pouvez pas regrouper ces écritures.", ['date' => \util\DateUi::numeric($date), 'paymentDate' => \util\DateUi::numeric($paymentDate)]),
			'Operation::merge.dateVatChange' => s("Votre structure devient ou cesse d'être redevable de la TVA entre ces deux dates. L'achat ou la vente ne peut pas passer de l'une à l'autre."),
			'Operation::merge.dateVatAnswer' => s("Indiquez d'abord si votre structure était redevable de la TVA sur cet exercice, en ouvrant « Modifier l'écriture » sur une de ces écritures."),
			'Operation::merge.dateVatSettings' => fn(\financialYear\FinancialYear $eFinancialYear) => s("Il manque des informations pour votre déclaration de TVA. <link>Indiquez-les d'abord</link>.", ['link' => '<a href="'.\structure\StructureUi::urlOverview(eFinancialYear: $eFinancialYear).'#'.\vat\VatUi::SETTINGS_STEP_ANCHOR.'">']),
			'Operation::merge.dateVatReopen' => fn(\financialYear\FinancialYear $eFinancialYear) => s("L'exercice {financialYear} a été clôturé sans que son régime de TVA soit indiqué. <link>Rouvrez-le</link>, puis indiquez son régime de TVA.", ['financialYear' => \financialYear\FinancialYearUi::getUnbreakableLabel($eFinancialYear), 'link' => '<a href="'.\structure\StructureUi::urlOverview(eFinancialYear: $eFinancialYear).'">']),
			'Operation::merge.dateVatMissing' => fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear->isClosed()
				? s("L'exercice {value} a été clôturé sans que son régime de TVA soit indiqué. Vous ne pouvez pas regrouper ces écritures.", \financialYear\FinancialYearUi::getUnbreakableLabel($eFinancialYear))
				: s("L'exercice {value} n'a pas de régime de TVA. Vous ne pouvez pas regrouper ces écritures.", \financialYear\FinancialYearUi::getUnbreakableLabel($eFinancialYear)),
			'Operation::merge.dateAccrual' => s("Ces écritures n'ont pas la même date. À l'engagement, la facture et son règlement restent deux groupes d'écritures. Ajoutez à chacun la ligne du tiers, au compte 401 pour un achat, 404 pour une immobilisation ou 411 pour une vente."),
			'Operation::merge.cashflows' => s("Ces écritures sont rattachées à des opérations bancaires différentes. Vous ne pouvez pas les regrouper."),
			'Operation::merge.invoicings' => s("Ces deux groupes d'écritures correspondent à des factures électroniques différentes. Vous ne pouvez pas les regrouper."),
			'Operation::merge.vatPending' => s("Une de ces écritures a de la TVA en attente de règlement. Ajoutez à chaque groupe la ligne du tiers, au compte 401 pour un achat ou 411 pour une vente."),
			'Operation::merge.bilan' => s("Une de ces écritures est dans un journal de bilan. Donnez le même journal à toutes les écritures avant de les regrouper."),
			'Operation::merge.cashReceipts' => s("Au livre des recettes, vous n'avez pas d'écritures à regrouper."),
			'Operation::merge.journalCode' => s("Choisissez le journal du groupe."),
			'Operation::attach.unbalanced' => fn(float $gap) => s("Ce rattachement laisserait un écart de {value} entre les débits et les crédits du groupe. Choisissez des écritures dont le montant correspond à l'opération bancaire.", \util\TextUi::money($gap)),
			'Operation::attach.cash' => fn(\cash\Cash $eCash) => s("Cette écriture appartient à l'opération n°{cash} du cahier de caisse n°{register}, qui la solde déjà. Elle ne peut donc pas être rattachée à une opération bancaire.", ['cash' => $eCash['position'], 'register' => $eCash['register']['id']]),
			'Operation::attach.opening' => s("Cette écriture reprend le bilan de l'exercice précédent, vous ne pouvez pas la rattacher à une opération bancaire. Enregistrez le règlement depuis l'opération bancaire."),
			'Operation::attach.origin' => fn(\bank\Cashflow $eCashflow) => s("Seule une écriture saisie au journal ou reprise d'un FEC peut être rattachée à une opération bancaire. Choisissez-en une autre ou <link>créez de nouvelles écritures</link>.", ['link' => AlertUi::getAllocateLink($eCashflow)]),
			'Operation::attach.bankLineMissing' => s("Cette écriture est déséquilibrée et n'a pas de ligne de banque. Ajoutez la ligne de banque avant de rattacher l'écriture."),
			'Operation::attach.payment' => fn(\bank\Cashflow $eCashflow, bool $isInvoice) => $isInvoice ?
				s("Cette facture n'a pas de ligne de banque. <link>Créez de nouvelles écritures</link> pour son règlement, ou <reconciliate>rapprochez l'opération bancaire</reconciliate>.", ['link' => AlertUi::getAllocateLink($eCashflow), 'reconciliate' => '<a href="'.\structure\StructureUi::urlConnected('/bank/reconciliation:create').'&cashflow='.$eCashflow['id'].'">']) :
				s("Cette écriture n'a pas de ligne de banque. <link>Créez de nouvelles écritures</link> pour son règlement.", ['link' => AlertUi::getAllocateLink($eCashflow)]),
			'Operation::attach.financialYear' => s("Choisissez une écriture de l'exercice de l'opération bancaire ou de l'exercice précédent."),
			'Operation::attach.accountNumberMissing' => s("Indiquez le numéro de compte comptable de cette banque dans ses paramètres avant de rattacher l'écriture."),
			'Operation::attach.bankLineLinked' => s("La ligne de banque de cette écriture est déjà rattachée à une autre opération bancaire. Choisissez une autre écriture."),
			'Operation::attach.bankLine' => fn(string $accountLabel, Operation $eOperationBank) => match($eOperationBank['type']) {
				Operation::DEBIT => s("Cette écriture ne correspond pas à l'opération bancaire. Choisissez une écriture avec une seule ligne au compte {account}, de {amount} au débit.", ['account' => '<b>'.encode($accountLabel).'</b>', 'amount' => \util\TextUi::money($eOperationBank['amount'])]),
				Operation::CREDIT => s("Cette écriture ne correspond pas à l'opération bancaire. Choisissez une écriture avec une seule ligne au compte {account}, de {amount} au crédit.", ['account' => '<b>'.encode($accountLabel).'</b>', 'amount' => \util\TextUi::money($eOperationBank['amount'])]),
			},
			'Operation::attach.cashflowLinked' => s("Cette opération bancaire est déjà rattachée à une écriture. Choisissez une autre opération."),
			'Operation::attach.cashflowClosed' => s("Vous ne pouvez plus rattacher d'écriture à cette opération bancaire. Choisissez une autre opération."),
			'Operation::attach.entryDeleted' => s("Cette écriture est introuvable, elle a peut-être été supprimée. Choisissez-en une autre."),
			'Operation::attach.severalEntries' => s("Rattachez une seule écriture à cette opération bancaire."),
			'Operation::attach.severalCashflows' => s("Choisissez une seule opération bancaire."),
			'Operation::attach.bankAccount' => fn(string $accountLabel) => s("Le compte {value} est celui de la banque de ces opérations, et le rattachement ajoute déjà sa ligne. Choisissez le compte d'où vient ou où va l'argent.", '<b>'.encode($accountLabel).'</b>'),
			'Operation::attach.bankAccountShared' => fn(string $accountLabel, bool $acceptAccountNumber) => s("Le compte {value} est celui de cette banque et de vos autres banques, et le rattachement ajoute déjà sa ligne. Pour un virement entre vos banques, choisissez le compte 58 des virements internes, puis rattachez l'opération de l'autre banque au même compte 58.", '<b>'.encode($accountLabel).'</b>').($acceptAccountNumber ? ' '.s("Donnez aussi à chaque banque son propre numéro de compte comptable dans ses paramètres, pour suivre chacune au grand livre.") : ''),
			'Operation::attach.unbalancedIncreased' => fn(float $before, float $after) => s("Ce rattachement ferait passer l'écart entre les débits et les crédits de {before} à {after}. Choisissez des écritures dont le montant correspond à l'opération bancaire.", ['before' => \util\TextUi::money($before), 'after' => \util\TextUi::money($after)]),
			'Operation::paidBy.thirdPartyEmployee' => s("Choisissez le salarié comme tiers de l'écriture au 421."),
			'Operation::paidBy.thirdPartySupplier' => s("Choisissez le fournisseur comme tiers de l'écriture au 401."),
			'Operation::paidBy.supplierAttached' => s("Ce justificatif est déjà rattaché à une opération bancaire. Enregistrez-le au compte du fournisseur, sans autre payeur."),
			'Operation::paidBy.cashflowAttached' => s("Ce justificatif est rattaché à l'opération bancaire qui le règle, et la banque y figure déjà. Passez la charge à son compte."),
			'Operation::paidBy.cashflowAmount' => s("Le montant dû au fournisseur n'est pas celui de l'opération bancaire qui le règle. Saisissez le montant de l'opération bancaire."),
			'Operation::paidBy.cashflowGone' => s("Le rapprochement avec l'opération bancaire a été annulé. Choisissez un autre payeur dans « Payé par »."),
			'Operation::paidBy.installment' => s("Choisissez dans « Payé par » l'opération bancaire du prélèvement de cette échéance."),
			'Operation::paidBy.installmentChanged' => s("Cette saisie ne correspond plus à l'échéance prélevée. Rechargez la page, et gardez sur chaque ligne la date du prélèvement."),
			'Operation::paidAt.check' => fn(bool $credit) => $credit ? s("Indiquez la date à laquelle le fournisseur a remboursé l'associé.") : s("Indiquez la date à laquelle l'associé a payé."),
			'Operation::paidAt.financialYear' => fn(bool $credit) => $credit ? s("Aucun exercice ouvert ne contient la date à laquelle le fournisseur a remboursé l'associé.") : s("Aucun exercice ouvert ne contient la date à laquelle l'associé a payé."),
			'Operation::paidAt.regime' => fn(bool $credit) => $credit ? s("Le fournisseur a remboursé l'associé dans un exercice tenu dans un autre type de comptabilité que celui du justificatif.") : s("L'associé a payé dans un exercice tenu dans un autre type de comptabilité que celui du justificatif."),
			// PCG, art. 1031-2 : la facture et son paiement sont deux mouvements, chacun dans l'exercice de sa date
			'Operation::paidAt.legalCategory' => fn(bool $credit) => $credit ? s("À la date du remboursement, votre exercice est celui d'une entreprise individuelle, qui n'a pas d'associé. Gardez l'avoir au compte 401 du fournisseur, sans autre payeur, puis enregistrez à sa date le remboursement à l'exploitant.") : s("À la date du paiement, votre exercice est celui d'une entreprise individuelle, qui n'a pas d'associé. Gardez la facture au compte 401 du fournisseur, sans autre payeur, puis enregistrez à sa date le paiement par l'exploitant."),
			'Operation::paidAt.date' => fn(bool $credit) => $credit ? s("Les écritures sont datées du jour où le fournisseur a remboursé l'associé. Changez « Remboursé le » plutôt que la date d'une écriture.") : s("Les écritures sont datées du jour où l'associé a payé. Changez « Payé le » plutôt que la date d'une écriture."),
			'Operation::paidAt.thirdParty' => fn(bool $credit) => $credit ? s("Ce justificatif n'a pas de fournisseur. Sans lui, le remboursement de l'associé ne peut être enregistré qu'à la date du justificatif.") : s("Ce justificatif n'a pas de fournisseur. Sans lui, le paiement par l'associé ne peut être enregistré qu'à la date du justificatif."),
			'Operation::paidAt.supplierAccount' => fn(bool $credit) => $credit ? s("Votre plan comptable n'a pas de compte 401. Sans lui, le remboursement de l'associé ne peut être enregistré qu'à la date du justificatif.") : s("Votre plan comptable n'a pas de compte 401. Sans lui, le paiement par l'associé ne peut être enregistré qu'à la date du justificatif."),
			'Operation::paidAt.supplier' => fn(bool $credit) => $credit ? s("L'avoir reste dû par le fournisseur jusqu'à ce qu'il rembourse l'associé. Gardez la première ligne au compte 401 du fournisseur, sans autre payeur.") : s("La facture reste due au fournisseur jusqu'au jour où l'associé la paie. Gardez la première ligne au compte 401 du fournisseur, sans autre payeur."),
			'Operation::paidAt.associateAccount' => fn(bool $credit) => $credit ? s("Ce compte courant n'est pas au plan de l'exercice où le fournisseur a remboursé l'associé. Choisissez « Un associé », puis son nom.") : s("Ce compte courant n'est pas au plan de l'exercice où l'associé a payé. Choisissez « Un associé », puis son nom."),
			'Operation::proof.notWritable' => s("Ce justificatif a déjà été pris en compte en comptabilité."),

			'Operation::paymentMethod.empty' => s("Le mode de paiement est nécessaire."),
			'Operation::paymentMethod.check' => s("Choisissez un mode de paiement dans la liste."),

			'JournalCode::name.check' => s("Donnez un nom au journal."),
			'JournalCode::code.check' => s("Le code d'un journal compte de 2 à 4 caractères."),
			'JournalCode::name.fec' => s("Retirez du nom les barres verticales |, tabulations et retours à la ligne."),
			'JournalCode::code.fec' => s("Retirez du code les barres verticales |, tabulations et retours à la ligne."),
			'JournalCode::code.duplicate' => s("Ce code est déjà celui d'un autre journal."),
			'JournalCode::isReversable.custom' => s("Seul un journal que vous avez créé peut changer de réglage d'extourne."),
			'JournalCode::isBilan.custom' => s("Seul un journal que vous avez créé peut changer de réglage de bilan."),

			'Pattern::name.check' => s("Donnez un nom à cette trame."),
			'Pattern::status.check' => s("Cette trame ne peut être qu'activée ou désactivée."),
			'Pattern::thirdParty.check' => s("Choisissez des tiers proposés."),
			'Pattern::thirdPartiesList.ids' => s("Envoyez les tiers en liste, chacun par son identifiant."),
			'Pattern::thirdPartiesList.unknown' => s("Un des tiers choisis n'existe pas ou a été supprimé."),
			'Pattern::thirdParty.tooMany' => s("Choisissez au plus {max} tiers pour une trame.", $options),
			'Pattern::privateShare.check' => s("La part privée doit être un pourcentage compris entre 0,01 et 100."),
			'Pattern::privateAccountNumber.check' => s("Choisissez un compte proposé pour la part privée."),
			'Pattern::privateAccountNumber.missing' => s("Indiquez le compte qui reçoit la part privée, ou laissez la part vide."),
			'Pattern::privateAccountNumber.unexpected' => s("Indiquez la part privée à envoyer sur ce compte, ou effacez le compte."),
			'Pattern::privateAccountLabel.check' => s("Choisissez un numéro de compte proposé pour la part privée."),
			'Pattern::privateAccountNumber.notExists' => s("Le compte de la part privée n'existe pas dans le plan comptable."),
			'Pattern::privateAccountLabel.inconsistency' => s("Choisissez un numéro de compte proposé pour la part privée, qui descende du compte choisi."),
			'Pattern::linesOverCovered' => s("Les parts des écritures de cette trame dépassent le montant. Gardez « Tout le montant » sur une seule écriture, ou répartissez le montant en parts avec une écriture « Ce qui reste à ventiler »."),
			'Pattern::linesList.object' => fn(string $entry) => s("{value} n'est pas un objet. Envoyez les lignes en liste, un objet par ligne.", encode($entry)),
			'Pattern::linesList.ids' => s("Indiquez dans id l'identifiant de la ligne à modifier, ou null pour une nouvelle ligne."),
			'Pattern::linesEmpty' => s("Ajoutez au moins une écriture à la trame avant d'enregistrer."),
			'Pattern::linesDuplicate' => s("La même écriture a été envoyée deux fois. Rechargez la page et recommencez."),
			'Pattern::linesSeveralRemaining' => s("Gardez « Ce qui reste à ventiler » sur une seule écriture."),
			'Pattern::linesNotCovered' => s("Les écritures de cette trame ne couvrent que {percentage} % du montant. Ajoutez une écriture qui prend tout le montant, ou ce qui reste à ventiler, ou complétez les parts jusqu'à 100 %.", $options),
			'Pattern::linesFixedNotCovered' => s("Les montants précis de cette trame ne couvrent pas tout le montant. Ajoutez une écriture « Tout le montant » ou « Ce qui reste à ventiler »."),
			'Pattern::patternRequiresAmount' => s("Renseignez le montant de l'écriture #1 : c'est lui que la trame ventile."),
			'Pattern::patternRequiresDate' => s("Renseignez la date de l'écriture #1 : elle est reprise sur les écritures de la trame."),
			'Pattern::patternRequiresBoth' => s("Renseignez la date et le montant de l'écriture #1 avant de choisir une trame."),
			'Pattern::patternInactive' => s("Cette trame est désactivée. Réactivez-la depuis vos trames pour vous en servir."),
			'Pattern::patternEmpty' => s("Cette trame ne contient aucune écriture. Complétez-la depuis vos trames pour vous en servir."),
			'Pattern::patternMissingAccount' => s("Un des comptes de cette trame n'existe pas dans le plan comptable de cet exercice. Corrigez la trame pour vous en servir."),
			'Pattern::patternProofWritten' => s("Une écriture est déjà enregistrée avec ce justificatif, vous ne pouvez pas y appliquer de trame."),
			'Pattern::patternProofUnreliable' => s("Les montants lus sur ce justificatif ne tombent pas juste. Corrigez-les sur sa fiche avant de choisir une trame."),
			'Pattern::patternSeveralRates' => s("Cette trame répartit le montant entre plusieurs comptes. Vous ne pouvez pas l'appliquer à un justificatif à plusieurs taux de TVA."),
			'Pattern::patternAutoLiquidation' => s("Cette trame répartit le montant entre plusieurs comptes. Vous ne pouvez pas l'appliquer à un justificatif autoliquidé."),
			'Pattern::patternAutoLiquidationCoefficient' => s("Cette trame ne déduit pas toute la TVA. Elle ne s'applique pas à un justificatif autoliquidé, choisissez une autre trame ou saisissez les comptes."),
			'Pattern::patternWithoutVat' => s("Cette trame enregistre l'achat sans TVA, alors que le justificatif en contient. Choisissez une autre trame ou saisissez les comptes."),
			'Pattern::patternVatGap' => s("Avec cette trame, la TVA serait de {vat} au lieu des {read} du justificatif. Elle n'est pas appliquée, choisissez une autre trame ou saisissez les comptes.", [
				'vat' => \util\TextUi::money($options['vat'] ?? 0),
				'read' => \util\TextUi::money($options['read'] ?? 0),
			]),
			'Pattern::patternVatGapUnsolved' => s("La TVA des écritures est de {vat} au lieu de {expected} pour ce justificatif. Corrigez la TVA d'une écriture avant d'enregistrer.", [
				'vat' => \util\TextUi::money($options['vat'] ?? 0),
				'expected' => \util\TextUi::money($options['expected'] ?? 0),
			]),
			'Pattern::patternOverflow' => \journal\PatternUi::getOverflow([
				'fixed' => $options['fixed'] ?? 0,
				'amount' => $options['amount'] ?? 0,
			]),

			'PatternLine::accountNumber.check' => s("Choisissez un compte proposé pour chaque écriture."),
			'PatternLine::accountNumber.notExists' => s("Un des comptes choisis n'existe pas dans le plan comptable."),
			'PatternLine::accountLabel.check' => s("Choisissez un numéro de compte proposé pour chaque écriture."),
			'PatternLine::accountLabel.inconsistency' => s("Le numéro de compte doit descendre du compte choisi sur la même écriture."),
			'PatternLine::description.check' => s("Le libellé d'une écriture ne peut pas être vide."),
			'PatternLine::type.check' => s("Indiquez si chaque écriture est un débit ou un crédit."),
			'PatternLine::amountMode.check' => s("Choisissez ce que chaque écriture prend du montant."),
			'PatternLine::amountMode.severalVatComplements' => s("Gardez un seul complément de TVA dans la trame : il reprend la part non déduite de toute la trame."),
			'PatternLine::amountMode.noVatAtAll' => s("Votre structure n'est pas assujettie à la TVA sur cet exercice : une écriture ne peut pas en compléter la part non déduite."),
			'PatternLine::amountMode.noVatToComplete' => s("Cette trame a plus de compléments de TVA que d'écritures qui déduisent leur TVA partiellement. Retirez un complément de TVA."),
			'PatternLine::vatRule.check' => s("Choisissez une règle de TVA proposée."),
			'PatternLine::vatRule.unexpected' => s("Laissez la règle de TVA vide pour un complément de TVA : il reprend la part non déduite de l'écriture qu'il complète."),
			'Pattern::privateShareWithAutoLiquidation' => s("Une trame ne peut pas combiner une part privée et une écriture en TVA autoliquidée : la TVA due porterait alors sur la seule part professionnelle, alors qu'elle est due sur la totalité de l'acquisition."),
			'PatternLine::vatRule.needsFullVat' => s("Sur une écriture en TVA autoliquidée, la TVA due et la TVA déductible sont écrites au même montant. Indiquez 100 % de TVA déductible."),
			'PatternLine::vatRule.needsVat' => s("Indiquez 100 % de TVA déductible pour une écriture en TVA autoliquidée."),
			'PatternLine::vatRule.exemptWithVat' => s("Cette écriture a de la TVA avec la règle « {value} », qui n'en admet pas. Choisissez une règle qui la déduit ou la collecte, ou effacez le taux de TVA et la TVA déductible.", ['value' => \journal\OperationUi::p('vatRule')->values[$options[0]] ?? $options[0]]),
			'PatternLine::vatCoefficient.missingVatComplement' => s("Une écriture ne déduit qu'une partie de sa TVA. Ajoutez une écriture « Complément de la TVA non déduite » pour enregistrer le reste."),
			'PatternLine::amountValue.check' => s("La part doit être un pourcentage compris entre 0,01 et 100."),
			'PatternLine::amountValue.missing' => s("Indiquez la part du montant d'entrée que prend cette écriture."),
			'PatternLine::amountValue.unexpected' => s("Laissez la part vide, sauf pour une écriture qui prend une part du montant d'entrée."),
			'PatternLine::amountFixed.check' => s("Le montant doit être supérieur à zéro."),
			'PatternLine::amountFixed.missing' => s("Indiquez le montant hors taxes que prend cette écriture."),
			'PatternLine::amountFixed.unexpected' => s("Laissez le montant vide, sauf pour une écriture qui prend un montant précis."),
			'PatternLine::vatRate.notAllowed' => s("Ce compte n'a pas de TVA : laissez le taux de TVA et la TVA déductible vides."),
			'PatternLine::vatCoefficient.notAllowed' => s("Ce compte n'a pas de TVA : laissez le taux de TVA et la TVA déductible vides."),
			'PatternLine::vatRate.unexpected' => s("Laissez le taux de TVA vide sur un complément de TVA, calculé sur la TVA des autres écritures."),
			'PatternLine::vatCoefficient.unexpected' => s("Laissez la TVA déductible vide sur un complément de TVA, calculé sur la TVA des autres écritures."),
			'PatternLine::vatRate.missing' => s("Cette écriture déduit une part de sa TVA, mais son compte n'a pas de taux. Indiquez le taux de TVA."),
			'PatternLine::vatRate.check' => s("Le taux de TVA doit être un pourcentage compris entre 0 et 100."),
			'PatternLine::vatCoefficient.check' => s("La part de TVA déduite doit être un pourcentage compris entre 0 et 100."),
			'PatternLine::vatCoefficient.missing' => s("Indiquez la TVA déductible, ou laissez le taux de TVA vide si cette écriture n'a pas de TVA."),
			'PatternLine::vatRate.unavailable', 'PatternLine::vatCoefficient.unavailable', 'PatternLine::vatRule.unavailable' => fn(int $line) => s("Votre comptabilité est tenue sans TVA, vous ne pouvez donc pas remplir ce champ à la ligne {value}. Envoyez null.", $line),

			'Operation::cashflow.accountNumberMissing' => s("Indiquez le numéro de compte comptable de cette banque dans ses paramètres avant d'enregistrer l'écriture."),
			'Operation::cashflow.unbalanced' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Le total des écritures saisies ne correspond pas au montant de l'opération bancaire. Vérifiez les montants, le sens entrée / sortie et la TVA.") :
				s("Le total des écritures saisies ne correspond pas au montant de l'opération bancaire. Vérifiez les montants, le sens débit / crédit et la TVA."),
			'Operation::cash.unbalanced' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Le total des écritures saisies ne correspond pas au montant de l'opération de caisse. Vérifiez les montants, le sens entrée / sortie et la TVA.") :
				s("Le total des écritures saisies ne correspond pas au montant de l'opération de caisse. Vérifiez les montants, le sens débit / crédit et la TVA."),
			'Operation::cash.dates' => s("Choisissez la même date pour les deux cahiers de caisse."),

			'Operation::description.check' => s("Saisissez un libellé."),

			'Operation::journalCode.check' => s("Choisissez un journal."),
			'Operation::journalCode.register' => s("Vous ne pouvez pas sortir d'un journal de bilan le report à nouveau du compte d'un cahier de caisse."),

			'Operation::document.check' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Saisissez un n° de facture ou de ticket valide") :
				s("Saisissez une pièce comptable valide."),
			'Operation::documentDate.check' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Saisissez une date de facture ou de ticket valide") :
				s("Saisissez une date de pièce comptable valide."),
			'Operation::thirdParty.check' => s("Choisissez un tiers."),

			'Operation::removeLinkedToAsset' => s("Une des écritures que vous retirez est rattachée à une immobilisation. Modifiez-la si besoin, mais pour la supprimer, supprimez le groupe d'écritures entier."),
			'Operation::removeLinkedToCashflow' => s("Une des écritures que vous retirez est rattachée à une opération bancaire. Dissociez d'abord le rattachement depuis les opérations bancaires."),
			'Operation::removeLinkedToDeferral' => s("Une des écritures que vous retirez est reportée en charge ou en produit constaté d'avance. Supprimez d'abord ce report à la clôture de l'exercice."),

			'Operation::deleteLinkedToAsset' => fn(array $assets, bool $acceptUnattach) => OperationUi::getAssetAcquisitionRefusal($assets, $acceptUnattach),
			'Operation::deleteAdvanceTakenOver' => fn(array $documents) => p("La pièce de {documents} reprend cet acompte. Supprimez d'abord ses écritures, puis celles de l'acompte.", "Les pièces de {documents} reprennent cet acompte. Supprimez d'abord leurs écritures, puis celles de l'acompte.", count($documents), ['documents' => implode(', ', array_map(encode(...), $documents))]),
			'Operation::deleteTakeover' => fn(string $reason, array $documents, int $payments) => match($reason) {
				'payment' => p("La pièce {documents} reprend les acomptes de la facture de ce règlement. Supprimez d'abord ses écritures, puis celles du règlement.", "Les pièces {documents} reprennent les acomptes des factures de ce règlement. Supprimez d'abord leurs écritures, puis celles du règlement.", count($documents), ['documents' => implode(', ', array_map(encode(...), $documents))]),
				'final' => p("Un règlement de la facture {documents} est déjà importé. Supprimez d'abord les écritures du règlement, puis celles de la facture. Si le règlement ne peut plus être supprimé, corrigez la facture par une nouvelle écriture.", "Des règlements de la facture {documents} sont déjà importés. Supprimez d'abord les écritures de chaque règlement, puis celles de la facture. Si un règlement ne peut plus être supprimé, corrigez la facture par une nouvelle écriture.", $payments, ['documents' => implode(', ', array_map(encode(...), $documents))])
			},
			'Operation::deleteVatFlipped' => s("Vous avez déjà déduit la TVA de cette facture avec son règlement. Supprimez les écritures de chaque règlement et de chaque rejet, en commençant par les plus récentes, puis celles de la facture. Si un règlement ne peut plus être supprimé, corrigez la facture par une nouvelle écriture."),
			'Operation::deleteVatSettlement' => fn(string $vatSettlement) => match($vatSettlement) {
				\preaccounting\CashflowEntryLib::VAT_SETTLEMENT_WRITTEN => s("Vous avez importé la TVA du règlement que cette écriture enregistre. Supprimez d'abord les écritures de cette TVA dans le journal, puis celle-ci."),
				\preaccounting\CashflowEntryLib::VAT_SETTLEMENT_FROZEN => s("Vous avez validé ou déclaré la TVA du règlement que cette écriture enregistre. Gardez cette écriture."),
			},
			'Operation::deleteVatFlip' => fn(string $document, string $reason) => match($reason) {
				'rejection' => s("Le règlement de la facture {document} a été rejeté. Supprimez d'abord les écritures du rejet, puis celles du règlement.", ['document' => encode($document)]),
				'settlement' => s("Vous avez payé de nouveau la facture {document} après ce rejet. Supprimez d'abord les écritures du nouveau règlement, puis celles du rejet.", ['document' => encode($document)]),
				'locked' => s("Vous avez validé ou déclaré le règlement de la facture {document}, et la TVA que vous avez déduite avec lui dépasse maintenant celle de la facture, avoirs déduits. Gardez les écritures de ce rejet.", ['document' => encode($document)]),
			},
			'Operation::updateVatFlip' => fn(string $document, string $reason) => match($reason) {
				'rejection' => s("Le règlement de la facture {document} a été rejeté. Supprimez d'abord les écritures du rejet, puis modifiez le règlement.", ['document' => encode($document)]),
				'settlement' => s("Vous avez payé de nouveau la facture {document} après ce rejet. Supprimez d'abord les écritures du nouveau règlement, puis modifiez le rejet.", ['document' => encode($document)]),
				'locked' => s("Vous avez validé ou déclaré le règlement de la facture {document}, et la TVA que vous avez déduite avec lui dépasse maintenant celle de la facture, avoirs déduits. Gardez le montant, le fournisseur et la pièce comptable de ce rejet.", ['document' => encode($document)]),
			},

			'Operation::notUpdatable' => s("Ces écritures ne peuvent plus être modifiées. Depuis l'ouverture du formulaire, elles ont peut-être été validées, rattachées à une déclaration de TVA ou ajoutées à la valeur d'une immobilisation ou d'une subvention. Dans ce dernier cas, dissociez d'abord l'immobilisation ou la subvention de l'écriture."),
			'Operation::vatFlippedNotUpdatable' => fn(bool $isLettered) => $isLettered ?
				s("Vous avez déjà déduit la TVA de cette facture avec son règlement. Vous pouvez encore corriger son libellé, sa pièce et son tiers ligne par ligne dans le livre-journal. Pour changer le reste, supprimez les écritures de chaque règlement et de chaque rejet, en commençant par les plus récentes, puis celles de la facture, et saisissez-la de nouveau. Si un règlement ne peut plus être supprimé, corrigez la facture par une nouvelle écriture.") :
				s("Vous avez déjà déduit la TVA de cette facture avec son règlement. Vous pouvez encore corriger son libellé ligne par ligne dans le livre-journal. Pour changer le reste, supprimez les écritures de chaque règlement et de chaque rejet, en commençant par les plus récentes, puis celles de la facture, et saisissez-la de nouveau. Si un règlement ne peut plus être supprimé, corrigez la facture par une nouvelle écriture."),
			'Operation::thirdPartyVatFlipped' => fn(Operation $eOperation) => ($eOperation['document'] !== NULL) ?
				s("Vous avez déjà déduit la TVA de la facture {document} avec son règlement. Corrigez son tiers ligne par ligne dans le livre-journal.", ['document' => encode($eOperation['document'])]) :
				s("Vous avez déjà déduit la TVA de la facture « {description} » du {date} avec son règlement. Corrigez son tiers ligne par ligne dans le livre-journal.", ['description' => encode($eOperation['description']), 'date' => \util\DateUi::numeric($eOperation['date'])]),
			'Operation::sharedBetweenCashflowsNotUpdatable' => s("Ces écritures sont réglées par plusieurs opérations bancaires et ne peuvent pas être modifiées. Dissociez d'abord les rattachements depuis les opérations bancaires."),

			'Operation::cashflow.notWaiting' => s("Les écritures comptables ont déjà été créées pour cette opération bancaire."),
			'Operation::cashflowRequiredForAttach' => s("Choisissez une opération bancaire."),
			'Operation::operationsRequiredForAttach' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Choisissez une écriture") :
				s("Choisissez une écriture comptable."),
			'Operation::thirdPartyRequiredForAttach' => s("Choisissez un tiers."),

			'Operation::thirdParty.unknown' => s("Choisissez un tiers pour ce paiement."),
			'Operation::amount.empty' => s("Indiquez un montant."),
			'Operation::amount.negative' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Le montant doit être positif. Choisissez entrée ou sortie pour modifier le sens de l'écriture.") :
				s("Le montant doit être positif. Utilisez le type débit / crédit pour modifier le sens de l'écriture."),
			'Operation::date.expense' => fn(array $assets) => p("{assets} est sorti avant cette date, et des frais de la ligne lui sont imputés. Retirez-les depuis la fiche du bien avant de redater l'écriture.", "{assets} sont sortis avant cette date, et des frais de la ligne leur sont imputés. Retirez-les depuis la fiche des biens avant de redater l'écriture.", count($assets), ['assets' => implode(', ', array_map(encode(...), $assets))]),
			'Operation::expense.shared' => fn(array $assets) => p("Des frais de cette ligne ont été imputés à {assets} depuis l'ouverture du formulaire. Rechargez la page avant d'enregistrer.", "Des frais de cette ligne ont été imputés à {assets} depuis l'ouverture du formulaire. Rechargez la page avant d'enregistrer.", count($assets), ['assets' => implode(', ', array_map(encode(...), $assets))]),
			'Operation::amount.expense' => fn(array $assets) => p("Les frais imputés à {assets} dépassent le nouveau montant de la ligne. Réduisez-les depuis la fiche du bien avant de corriger l'écriture.", "Les frais imputés à {assets} dépassent le nouveau montant de la ligne. Réduisez-les depuis la fiche des biens avant de corriger l'écriture.", count($assets), ['assets' => implode(', ', array_map(encode(...), $assets))]),

			'Operation::cashLedger.gone' => s("Votre cahier et votre comptabilité ne montrent plus cet écart. Rouvrez « Corriger » depuis la page du cahier."),
			'Operation::cashLedger.amount' => s("Saisissez sur le compte du cahier le montant de l'écart, ni plus ni moins."),
			'Operation::cashLedger.register' => s("Vous ne pouvez pas utiliser ici le compte d'un autre cahier de caisse."),

			'Operation::date.check' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("La date doit correspondre à l'année actuellement ouverte.") :
				s("La date doit correspondre à l'exercice comptable actuellement ouvert."),
			'Operation::date.financialYear' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("La date doit correspondre à une année ouverte.") :
				s("La date doit correspondre à un exercice comptable ouvert."),
			'Operation::date.severalFinancialYears' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Toutes les lignes d'une même écriture doivent être datées de la même année.") :
				s("Toutes les lignes d'une même écriture doivent être datées du même exercice comptable."),
			'Operation::accountLabel.register' => fn(\journal\Operation $e, string $accountLabel) => \cash\RegisterUi::getAccountHeld($e['eRegisterHolder'], $accountLabel).' '.s("Passez par votre cahier de caisse pour créer cette opération."),
			'Operation::accountLabel.registerOpening' => fn(\journal\Operation $e, string $accountLabel) => \cash\RegisterUi::getAccountHeld($e['eRegisterHolder'], $accountLabel).' '.s("Les à-nouveaux de cet exercice viennent de l'exercice précédent. Si le solde initial de votre cahier est faux, corrigez-le depuis le cahier. Si ces espèces manquent à l'exercice précédent, corrigez cette erreur dans l'exercice en cours, ou dans le précédent s'il est encore ouvert."),
			'Operation::accountLabel.inconsistency' => s("Le numéro de compte doit commencer par les mêmes chiffres que le compte."),
			'Operation::accountLabel.format' => s("Le numéro de compte doit être composé exactement de 8 chiffres."),

			'Operation::FinancialYear.notUpdatable' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Il n'est plus possible d'écrire dans cette année.") :
				s("Il n'est plus possible d'écrire dans cet exercice comptable."),

			'Operation::lettering.alone' => s("Un lettrage réunit au moins deux écritures."),
			'Operation::lettering.scope' => s("Ces écritures ne peuvent plus être lettrées ou délettrées ensemble : l'une d'elles a changé depuis l'affichage. Rechargez la page et recommencez."),
			'Operation::lettering.accounts' => s("Un lettrage réunit les écritures d'un seul compte."),
			'Operation::lettering.unchanged' => s("Ces écritures sont déjà lettrées partiellement ensemble."),

			'Operation::vatRuleNoWithVatValue.inconsistency' => (empty($options[0]) ? s("Une des écritures a un montant de TVA sans règle de TVA. Choisissez une règle de TVA.") : s("Une des écritures a un montant de TVA avec la règle « {value} ». Choisissez une autre règle ou effacez la TVA.", OperationUi::p('vatRule')->values[$options[0]])),
			'Operation::vatRate.missing' => s("Indiquez le taux, ou choisissez une règle sans TVA comme « Exonéré de TVA »."),
			'Operation::vatRate.max' => s("Le taux de TVA ne peut pas dépasser {value}.", s("{value} %", \util\TextUi::number(\product\ProductSetting::getVatRateMax(\structure\Structure::getConnected()), NULL))),
			'Operation::vatStd.unknown' => s("Le compte choisi n'indique pas si sa TVA est collectée ou déductible. Choisissez la règle « Avec TVA (collectée) » ou « Avec TVA (déductible) »."),

			'Operation::document.prepare' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Le n° de facture ou de ticket est obligatoire.") :
				s("La pièce comptable est obligatoire."),
			'Operation::vatRate.empty' => s("Saisissez le taux de TVA de ces ventes, ou 0 si elles sont exonérées."),

			'Operation::validate.missingDocument' => \structure\Structure::getConnected()->acceptProof()
				? s("Une écriture sans pièce comptable ni justificatif ne peut pas être validée.<br /><link>Retrouver mes écritures sans pièce comptable ni justificatif</link>", ['link' => '<a class="btn btn-transparent" href="'.\structure\StructureUi::urlFinancialYear(eStructure: \structure\Structure::getConnected()).'/journal/livre-journal?hasDocument=0">'])
				: s("Vous ne pouvez pas valider une écriture sans pièce comptable.<br /><link>Retrouver mes écritures sans pièce comptable</link>", ['link' => '<a class="btn btn-transparent" href="'.\structure\StructureUi::urlFinancialYear(eStructure: \structure\Structure::getConnected()).'/journal/livre-journal?hasDocument=0">']),

			'OperationAsset::asset.empty' => s("Choisissez une immobilisation."),
			'OperationAsset::asset.check' => s("Choisissez une immobilisation."),
			'OperationAsset::asset.canAttach' => s("Une immobilisation amortie, dépréciée, cédée ou mise au rebut ne reçoit plus de dépense complémentaire. Créez une fiche si c'est un nouvel achat."),
			'OperationAsset::asset.canAttachGrant' => s("Vous ne pouvez plus rattacher de versement complémentaire à cette subvention. Créez une fiche si c'est un nouveau versement."),
			'OperationAsset::mode.check' => s("Choisissez le type de rattachement."),
			'OperationAsset::operation.empty' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Choisissez une écriture") :
				s("Choisissez une écriture comptable."),
			'OperationAsset::operation.noAmountLeft' => s("Il n'est plus possible de ventiler cette écriture comptable"),
			'OperationAsset::operation.cashReceipts' => s("Au livre des recettes, vous ne pouvez rattacher à une immobilisation que l'achat du bien, à son compte d'immobilisation, et le produit de sa cession, au compte {value} ou {financial}.", ['value' => \account\AccountSetting::PRODUCT_ASSET_VALUE_CLASS, 'financial' => \account\AccountSetting::PRODUCT_FINANCIAL_ASSET_VALUE_CLASS]),
			'OperationAsset::operation.closedAdd' => s("Rattachez l'écriture d'un exercice clos comme justification : elle ne peut plus augmenter la valeur de la fiche."),
			'OperationAsset::operation.alreadyAttached' => s("Cette écriture est déjà rattachée à cette immobilisation. Rattachez le montant restant à une autre immobilisation, ou utilisez d'abord le bouton « Dissocier » s'il est proposé."),
			'OperationAsset::operation.previousOpen' => fn(\financialYear\FinancialYear $eFinancialYear, string $issue) => match($issue) {
				OperationAsset::ISSUE_CLOSE => s("Cette écriture compterait déjà dans l'exercice {value}, qui est encore ouvert. Clôturez d'abord cet exercice, puis rattachez l'écriture.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
				OperationAsset::ISSUE_REDUCTION => s("Cette écriture compterait déjà dans l'exercice {value}, qui est encore ouvert. Si l'avoir est daté de {value}, supprimez cette écriture, saisissez-la à la date de l'avoir et rattachez-la à la fiche du bien.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
				OperationAsset::ISSUE_REDUCTION_KEPT => s("Cette écriture compterait déjà dans l'exercice {value}, qui est encore ouvert.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
				OperationAsset::ISSUE_GRANT => s("Ce versement compterait déjà dans la reprise au résultat de l'exercice {value}, qui est encore ouvert. Créez une fiche pour ce versement.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
				OperationAsset::ISSUE_CHARGE => s("Cette dépense compterait déjà dans l'exercice {value}, qui est encore ouvert. Passez-la à un compte d'immobilisation, puis créez une fiche, avec la durée qui reste au bien si la dépense ne sert pas sans lui.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
				OperationAsset::ISSUE_ASSET => s("Cette dépense compterait déjà dans l'exercice {value}, qui est encore ouvert. Créez une fiche pour cette dépense, avec la durée qui reste au bien si elle ne sert pas sans lui.", \financialYear\FinancialYearUi::getYear($eFinancialYear)),
			},
			'OperationAsset::operation.alreadySold' => s("La vente de cette immobilisation est déjà enregistrée au journal."),
			'OperationAsset::operation.saleOnDelivery' => s("La TVA de cette vente est due à sa date de cession, enregistrez la vente depuis la fiche de l'immobilisation."),
			'OperationAsset::asset.noAmountLeft' => s("Il n'est plus possible de ventiler cette immobilisation"),
			'OperationAsset::amount.check', 'OperationAsset::amount.remaining' => s("Indiquez un montant à rattacher, au plus ce qui reste à ventiler"),
			'OperationAsset::amount.twin' => s("Cette écriture est déjà comprise dans la valeur de l'immobilisation. Rattachez-la comme justification."),

			'Deferral::operation.check', 'Deferral::operation.deferrable' => s("Choisissez une écriture de charge ou de produit de l'exercice."),
			'Deferral::startDate.check' => s("Indiquez le début de la période."),
			'Deferral::endDate.check' => s("Indiquez la fin de la période."),
			'Deferral::endDate.valid' => s("La période doit finir après la clôture de l'exercice."),
			'Deferral::endDate.after' => s("La période doit finir après son début."),
			'Deferral::amount.check' => s("Indiquez la part à reporter."),
			'Deferral::amount.operation' => s("La part à reporter ne peut pas dépasser le montant de l'écriture."),
			'Deferral::financialYear.check' => s("Cet exercice est clos, vous ne pouvez plus y saisir de report."),

			default => null

		};

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Operation::created' => s("L'écriture est enregistrée."),
			'Operation::createdCashLedger' => s("L'écriture est dans votre livre-journal, modifiable jusqu'à sa validation."),
			'Operation::createdCreateAsset' => s("L'écriture est enregistrée, et sa fiche d'immobilisation reste à créer ou à rattacher."),
			'Operation::createdSeveral' => s("Les écritures sont enregistrées."),
			'Operation::createdSeveralCreateAsset' => s("Les écritures sont enregistrées, et chaque fiche d'immobilisation reste à créer ou à rattacher."),
			'Operation::creditRateMissing' => s("L'écriture est enregistrée. Indiquez aussi le taux de TVA de cet avoir, pour corriger la TVA que vous avez déjà déduite sur les factures de ce fournisseur."),
			'Operation::creditUnlinked' => s("L'écriture est enregistrée. Si cet avoir corrige une facture que vous avez déjà payée, indiquez le numéro de cette facture dans la pièce comptable et gardez celui de l'avoir dans le libellé, pour réduire la TVA que vous avez déduite."),
			'Operation::update' => s("L'écriture est modifiée."),
			'Operation::updated' => s("L'écriture est modifiée."),
			'Operation::updatedSeveral' => s("Les écritures sont modifiées."),
			'Operation::updatedCreateAsset' => s("L'écriture est modifiée, et sa fiche d'immobilisation reste à créer ou à rattacher."),
			'Operation::updatedSeveralCreateAsset' => s("Les écritures sont modifiées, et chaque fiche d'immobilisation reste à créer ou à rattacher."),
			'Operation::deleted' => s("L'écriture est supprimée."),
			'Operation::deletedVatExcess' => s("L'écriture est supprimée.").' '.self::getVatExcess($options['excesses']),
			'Operation::updatedVatExcess' => s("L'écriture est modifiée.").' '.self::getVatExcess($options['excesses']),
			'Operations::updatedVatExcess' => s("Les écritures sont modifiées.").' '.self::getVatExcess($options['excesses']),
			'Operation::lettered' => s("Les écritures sont lettrées."),
			'Operation::letteredPartially' => s("Les écritures sont lettrées partiellement."),
			'Operation::unlettered' => s("Les écritures sont délettrées."),
			'Operations::attached' => s("Les écritures sont rattachées."),
			'Operation::merged' => s("Les écritures sont regroupées."),
			'Operation::attached' => s("L'écriture est rattachée."),
			'Operation::attachedMultiple' => s("L'écriture est rattachée aux opérations bancaires sélectionnées."),

			'Operations::updated' => s("Les écritures sont modifiées."),
			'Operation::groups.validated' => s("Les écritures sont validées."),
			'Operation::group.validated' => s("L'écriture est validée."),

			'Declaration:created' => s("La déclaration de TVA est créée."),

			'Pattern::createdFromOperations' => s("La trame est créée."),
			'Pattern::updated' => s("La trame est modifiée."),
			'Pattern::deleted' => s("La trame est supprimée. Les écritures déjà enregistrées n'ont pas changé."),

			'JournalCode::created' => s("Le journal est créé."),
			'JournalCode::deleted' => s("Le journal est supprimé."),
			'JournalCode::accountsUpdated' => s("Les numéros de compte de ce journal sont modifiés."),

			default => null

		};


	}

	/** Publique et nommée par sa classe : `FailWatch::getMessage()` joue la fonction d'un message dans sa propre portée. */
	public static function getAllocateLink(\bank\Cashflow $eCashflow): string {
		return '<a href="'.\structure\StructureUi::urlConnected('/bank/cashflow:allocate').'&id='.$eCashflow['id'].'">';
	}

	/**
	 * La déduction d'un règlement validé ou déclaré qu'un geste sur un autre rend trop forte : la ligne de la déclaration où la reverser.
	 *
	 * @param list<array{document: string, amount: float}> $excesses `vat\SettlementLib::getNewExcesses()`
	 */
	private static function getVatExcess(array $excesses): string {

		$sentences = array_map(fn(array $excess) => s("La TVA que vous avez déduite sur la facture {document} dépasse maintenant de {amount} celle de vos paiements.", [
			'document' => encode($excess['document']),
			'amount' => \util\TextUi::money($excess['amount']),
		]), $excesses);

		$sentences[] = p(
			"Cet écart sera pris en compte à votre prochain paiement de cette facture. Si vous ne payez plus rien, reversez ce montant sur votre prochaine déclaration, ligne « TVA antérieurement déduite à reverser ».",
			"Ces écarts seront pris en compte à vos prochains paiements de ces factures. Si vous ne payez plus rien, reversez ces montants sur votre prochaine déclaration, ligne « TVA antérieurement déduite à reverser ».",
			count($excesses)
		);

		return implode(' ', $sentences);

	}

}
?>

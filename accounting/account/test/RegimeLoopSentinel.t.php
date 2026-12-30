<?php
namespace account;

/**
 * Les boucles `eachRegime()` et `eachSwitch()` qui annoncent encore un assujettissement à la TVA que la structure du cas ne
 * porte pas quand le scénario finit. La plupart rejouent un cas sous une étiquette fausse, les autres jugent juste sans que
 * la garde le voie : la raison de chaque ligne le dit.
 *
 * `AccountingTest::playRegime()` refuse une telle boucle, sauf celles-ci, qui existaient avant ce refus. La liste ne fait
 * que diminuer : une boucle neuve ne s'y ajoute pas, elle pose l'assujettissement par `applyRegime()` ou passe par
 * `eachAccountingMode()`. Une boucle déclarée se corrige comme sa raison le dit, et sa ligne part dans le même diff, sans
 * quoi son test échoue. La dernière ligne partie, la liste part avec ce qui la lit dans `Accounting.t.php` et dans
 * `RegimeLoop.t.php`.
 *
 * Ici ne se vérifie qu'une chose que les tests déclarés ne peuvent pas voir : chaque ligne désigne une méthode qui existe.
 *
 * Lancement : dev/test package=account file=RegimeLoopSentinel
 */
class RegimeLoopSentinelTest extends \dev\SentinelTest {

	const NOT_READ = 'le produit ne le lit pas sur ce chemin : la boucle passe par eachAccountingMode()';

	const READ = 'le produit le lit et le cas n\'en affirme rien : il se pose par applyRegime(), avec une affirmation qui en dépend';

	const WITHOUT_DECLARATION = 'une structure sans TVA n\'a pas de déclaration : le scénario se rend sur elle avant de rien affirmer';

	// Les suivantes sont des scénarios justes, que la garde ne reconnait pas : elle juge ce que porte la structure du cas à la fin

	const RESTORED = 'posé en mémoire le temps d\'un appel et rendu avant la fin : il se pose par applyRegime()';

	const GIVEN = 'donné par le décor ou en argument au produit, sans que la structure le porte : il se pose aussi par applyRegime()';

	const OTHER_STRUCTURE = 'porté par une autre structure : il se pose aussi sur celle du cas, par applyRegime()';

	const RETURNED = 'posé après une sortie qui affirme déjà : il se pose en tête du scénario';

	const CHANGED = 'posé, puis changé pour éprouver le passage à l\'autre : ce passage se joue dans un scénario à lui';

	const DECLARED = [
		'accounting/asset/test/Allocation.t.php:testPartialDisposalWithoutRecovery' => self::READ,
		'accounting/asset/test/SaleOperationsAccrual.t.php:testCashAccountingProposesOnePieceFromTheBank' => self::GIVEN,
		'accounting/bank/test/CashflowSimilar.t.php:testReplayFollowsTheCurrentAmount' => self::GIVEN,
		'accounting/cash/test/AccountRequired.t.php:testFeeAccountFollowsRegime' => self::NOT_READ,
		'accounting/cash/test/RegisterOpening.t.php:testOnlyTheOpeningEntersARegisterAccount' => self::NOT_READ,
		'accounting/company/test/Onboarding.t.php:testCreatesUnderEachRegime' => self::NOT_READ,
		'accounting/company/test/Onboarding.t.php:testUpdateFinancialYearToCashReceiptsDropsIncomeTax' => self::NOT_READ,
		'accounting/company/test/Onboarding.t.php:testUpdateFinancialYearWhileEmpty' => self::NOT_READ,
		'accounting/fees/test/Assignment.t.php:testAssignedCountsForTheBeneficiary' => self::NOT_READ,
		'accounting/fees/test/Beneficiary.t.php:testCommonCasesAcrossRegimes' => self::NOT_READ,
		'accounting/financialYear/test/AccountingTypeChoice.t.php:testReelNormalImposesAccrual' => self::NOT_READ,
		'accounting/financialYear/test/AccountingTypeChoice.t.php:testWholeMatrix' => self::NOT_READ,
		'accounting/financialYear/test/AccountingTypeRequalify.t.php:testCashReceiptsKeepsCash' => self::NOT_READ,
		'accounting/financialYear/test/AssociationTaxSystem.t.php:testNewFinancialYear' => self::NOT_READ,
		'accounting/financialYear/test/AssociationTaxSystem.t.php:testProposals' => self::NOT_READ,
		'accounting/financialYear/test/AssociationTaxSystem.t.php:testStoredFinancialYear' => self::NOT_READ,
		'accounting/financialYear/test/CashReceiptsOrphanYear.t.php:testCreatesNothingBackwardInAnyRegime' => self::NOT_READ,
		'accounting/financialYear/test/ClosingAbnormalBalance.t.php:testLockedEntriesLeaveOnlyAdvice' => self::RESTORED,
		'accounting/financialYear/test/ClosingBank.t.php:testPointsFollowTheRegime' => self::READ,
		'accounting/financialYear/test/ClosingCashReceipts.t.php:testNextAccountingWarns' => self::NOT_READ,
		'accounting/financialYear/test/ClosingCashReceipts.t.php:testRealClosingGesturesAreClosed' => self::NOT_READ,
		'accounting/financialYear/test/ClosingFrozenBalance.t.php:testOnlyRecentThirdPartiesAreListed' => self::RESTORED,
		'accounting/financialYear/test/ClosingLoanDebit.t.php:testCloseAndRecloseRefuseLoanDebit' => self::NOT_READ,
		'accounting/financialYear/test/ClosingLock.t.php:testRecloseSinceReadIsRefused' => self::NOT_READ,
		'accounting/financialYear/test/ClosingUnbalancedFecImport.t.php:testAttachedFecImportGroupStaysOut' => self::READ,
		'accounting/financialYear/test/ClosingUnbalancedFecImport.t.php:testAttachedTogetherWithAWriteGroupBlocksByTheBalance' => self::READ,
		'accounting/financialYear/test/ClosingUnbalancedFecImport.t.php:testFecImportGroupsDoNotBlock' => self::READ,
		'accounting/financialYear/test/ClosingUnbalancedFecImport.t.php:testWriteGroupBlocks' => self::READ,
		'accounting/financialYear/test/ClosingUnbalancedGroups.t.php:testWritableGroupsRefuseTheClosing' => self::READ,
		'accounting/financialYear/test/ClosingVatRounding.t.php:testTheClosingPointAcrossRegimes' => self::RESTORED,
		'accounting/financialYear/test/DeleteVatDeclaration.t.php:testADeclarationDepositedSinceTheScreenRefusesTheDeletion' => self::NOT_READ,
		'accounting/financialYear/test/DeleteVatDeclaration.t.php:testADepositedDeclarationRefusesTheDeletion' => self::NOT_READ,
		'accounting/financialYear/test/DeleteVatDeclaration.t.php:testAReopenedDeclarationWithACaughtUpOperationRefusesTheDeletion' => self::NOT_READ,
		'accounting/financialYear/test/DeleteVatDeclaration.t.php:testAReopenedDeclarationWithItsTraceRefusesTheDeletion' => self::NOT_READ,
		'accounting/financialYear/test/DeleteVatDeclaration.t.php:testAnExerciseWithoutDepositedDeclarationIsDeleted' => self::NOT_READ,
		'accounting/financialYear/test/Deletion.t.php:testEachNatureIsCountedForItsOwnFinancialYear' => self::NOT_READ,
		'accounting/financialYear/test/Deletion.t.php:testEmptyNaturesAreOmitted' => self::NOT_READ,
		'accounting/financialYear/test/EntryBalance.t.php:testDepreciationExcludesVat' => self::GIVEN,
		'accounting/financialYear/test/EntryBalance.t.php:testIsEntryBalance' => self::NOT_READ,
		'accounting/financialYear/test/FecAttestation.t.php:testOfferedOnlyWhenComplete' => self::NOT_READ,
		'accounting/financialYear/test/OpeningAfterCashReceipts.t.php:testOpenFollowsThePreviousMode' => self::NOT_READ,
		'accounting/financialYear/test/OpeningAfterCashReceipts.t.php:testRefusedOutsideEntryBalance' => self::NOT_READ,
		'accounting/financialYear/test/OpeningAfterCashReceipts.t.php:testTowardsMicro' => self::NOT_READ,
		'accounting/financialYear/test/OpeningReversalTenue.t.php:testReversalFollowsAccountingMode' => self::NOT_READ,
		'accounting/financialYear/test/OpeningThirdPartyDetail.t.php:testAccrualOpeningReportsThirdPartiesLineByLine' => self::NOT_READ,
		'accounting/financialYear/test/Review.t.php:testTheFuelQuestionOnlyInMainland' => self::RETURNED,
		'accounting/invoicing/test/UblIssued.t.php:testACreditNoteIssuedWithoutPaymentMeans' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAPackagedInvoice' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAPassCreditNote' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAPassFinal' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testASharedSale' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAnIntraCommunitySupply' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAnInvoiceIssuedInPackages' => self::OTHER_STRUCTURE,
		'accounting/invoicing/test/UblIssued.t.php:testAnInvoiceWithReferenceAndOrganicMention' => self::OTHER_STRUCTURE,
		'accounting/journal/test/CashReceiptsResult.t.php:testAnInvestmentStaysOutOfTheResult' => self::READ,
		'accounting/journal/test/IncomeBookCashGap.t.php:testTheMicroBaBookKeepsTheSumReceived' => self::NOT_READ,
		'accounting/journal/test/IncomeBookCashGap.t.php:testTheMicroEntrepriseBookKeepsTheSumReceived' => self::NOT_READ,
		'accounting/journal/test/PatternReplacedApi.t.php:testWrongTypesAreRefused' => self::CHANGED,
		'accounting/journal/test/PurchaseBook.t.php:testAMicroEntrepriseRegisterReadsEveryPurchase' => self::NOT_READ,
		'accounting/journal/test/PurchaseBook.t.php:testTheRegisterReadsCommercialPurchases' => self::NOT_READ,
		'accounting/journal/test/SetNumbers.t.php:testEachRegimeNumbersAtTheClosingOnly' => self::READ,
		'accounting/loan/test/Gap.t.php:testTheRegimes' => self::NOT_READ,
		'accounting/loan/test/Loan.t.php:testTheAccountByRegime' => self::NOT_READ,
		'accounting/loan/test/Loan.t.php:testTheBankFieldsByRegime' => self::NOT_READ,
		'accounting/overview/test/Threshold.t.php:testTheMicroEntrepriseCardHasNoVerdict' => self::NOT_READ,
		'accounting/preaccounting/test/ExportSearchAccrual.t.php:testCounterpartFrozenAtAccrual' => self::NOT_READ,
		'accounting/preaccounting/test/ExportSearchAccrual.t.php:testPeriodFollowsPaymentDate' => self::READ,
		'accounting/preaccounting/test/FecAccrual.t.php:testInvoiceAcrossRegimes' => self::READ,
		'accounting/preaccounting/test/FecCash.t.php:testDescriptionIsTheLabelOfTheEntry' => self::NOT_READ,
		'accounting/preaccounting/test/ImportScreenAccrual.t.php:testSummaryAcrossRegimes' => self::READ,
		'accounting/preaccounting/test/ImportSummaryScreen.t.php:testAdvancePaymentCountsWhereTheImportTakesIt' => self::READ,
		'accounting/preaccounting/test/ImportZeroDocument.t.php:testBankPaymentOfEmptiedSaleWaits' => self::READ,
		'accounting/preaccounting/test/ImportZeroDocument.t.php:testExportNamesPaymentOfEmptiedSale' => self::READ,
		'accounting/preaccounting/test/ImportZeroDocument.t.php:testWalletPaymentOfEmptiedSaleWaits' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeASaleGestureStaysOffItsInvoice' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeAnInvoiceTakesNoLineForTheGesturesOfItsSale' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeTheBankAndTheAccountingWriteTheirLines' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeTheCashImportWritesOneLine' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeTheHistoryLinksToTheOperationAndTheEntries' => self::READ,
		'accounting/preaccounting/test/InvoiceHistory.t.php:testEachRegimeTheRepairWritesOnce' => self::READ,
		'accounting/preaccounting/test/MonthSummaryAccrual.t.php:testTimelineAcrossRegimes' => self::READ,
		'accounting/preaccounting/test/PurchaseCreditNoteSettlement.t.php:testCompensatedReconciliation' => self::GIVEN,
		'accounting/preaccounting/test/SettlementJournal.t.php:testBankSettlementJournalAcrossRegimes' => self::READ,
		'accounting/preaccounting/test/ThirdPartyLongAccount.t.php:testALongCustomerAccountCrossesTheChainAcrossRegimes' => self::READ,
		'accounting/preaccounting/test/VatChargeabilityByDate.t.php:testSettlementOfAnEarlierInvoiceReleasesItsPendingVat' => self::READ,
		'accounting/taxReturn/test/Control.t.php:testCowsPeriodByRegime' => self::GIVEN,
		'accounting/taxReturn/test/Control.t.php:testCowsReductionByRegime' => self::GIVEN,
		'accounting/taxReturn/test/Control.t.php:testForm2143CowsReductionByRegime' => self::GIVEN,
		'accounting/taxReturn/test/Control.t.php:testForm2143UncomputedByRegime' => self::GIVEN,
		'accounting/taxReturn/test/Control.t.php:testUncomputedByRegime' => self::GIVEN,
		'accounting/taxReturn/test/CowsAssociates.t.php:testEarlWithOneOperatingAssociateOfTwo' => self::GIVEN,
		'accounting/taxReturn/test/CowsAssociates.t.php:testForm2143' => self::GIVEN,
		'accounting/taxReturn/test/CowsUnchecked.t.php:testAlertByRegime' => self::GIVEN,
		'accounting/taxReturn/test/DeclarantIdentity.t.php:testEachRegime' => self::NOT_READ,
		'accounting/taxReturn/test/Declaration.t.php:testRegimes' => self::NOT_READ,
		'accounting/taxReturn/test/DepUnchecked.t.php:testForm2143YearMissing' => self::GIVEN,
		'accounting/taxReturn/test/DepUnchecked.t.php:testYearMissing' => self::GIVEN,
		'accounting/taxReturn/test/FixedAssetReputedBeforeOtf.t.php:testDeclaredBefore' => self::NOT_READ,
		'accounting/taxReturn/test/FixedAssetReputedBeforeOtf.t.php:testForfaitResumed' => self::READ,
		'accounting/taxReturn/test/FixedAssetReputedBeforeOtf.t.php:testFromStartDate' => self::NOT_READ,
		'accounting/taxReturn/test/FixedAssetResumedRounding.t.php:testResumedShareAtDisposal' => self::NOT_READ,
		'accounting/taxReturn/test/FixedAssetResumedRounding.t.php:testResumedShareBoundedByPlan' => self::NOT_READ,
		'accounting/taxReturn/test/Form2143Detail.t.php:testBreedingSaleByRegime' => self::GIVEN,
		'accounting/taxReturn/test/Form2143Detail.t.php:testOtherFormsByRegime' => self::GIVEN,
		'accounting/taxReturn/test/LegalForm.t.php:testTheForm2033Controls' => self::NOT_READ,
		'accounting/taxReturn/test/LegalForm.t.php:testTheOverviewCard' => self::NOT_READ,
		'accounting/taxReturn/test/LegalForm.t.php:testThePreviousYearAndTheDepositedCard' => self::NOT_READ,
		'accounting/taxReturn/test/LegalForm.t.php:testTheReducedRateOfAnAssociation' => self::NOT_READ,
		'accounting/taxReturn/test/LegalForm.t.php:testTheReviewOfAnAssociation' => self::READ,
		'accounting/taxReturn/test/LegalForm.t.php:testTheTaxReturnOfEachForm' => self::GIVEN,
		'accounting/taxReturn/test/LegalForm.t.php:testWhatTheFormSays' => self::NOT_READ,
		'accounting/taxReturn/test/PlanClosed.t.php:testFormShownFollowsPlan' => self::READ,
		'accounting/taxReturn/test/PlanClosed.t.php:testOnlyAgriculturalPlanOpens' => self::NOT_READ,
		'accounting/taxReturn/test/PlanClosed.t.php:testPublicCopyHasNoException' => self::NOT_READ,
		'accounting/taxReturn/test/PlanClosed.t.php:testSendAccessFollowsPlan' => self::NOT_READ,
		'accounting/taxReturn/test/Vat.t.php:testRegimes' => self::GIVEN,
		'accounting/town/test/Entry.t.php:testSceneAndTeaserNeverTogether' => self::NOT_READ,
		'accounting/town/test/Result.t.php:testSameAsDashboardInEveryRegime' => self::NOT_READ,
		'accounting/town/test/Town.t.php:testSameAsDashboardInEveryRegime' => self::NOT_READ,
		'accounting/vat/test/DeclarationAttachment.t.php:testACaughtUpDeductionIsWrittenApart' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testADeclarationThatTookEntriesIsNotReset' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testARejectedSendingOfAReopenedDeclarationKeepsItsDeposit' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testAReopenedDeclarationKeepsWhatItTook' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testAnAttachedEntrySaysWhichDeclarationFrozeIt' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testSalesOfAPreviousYearAboveTheThresholdAreLeftToARectification' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationAttachment.t.php:testTheLiquidationBelongsToItsDeclaration' => self::WITHOUT_DECLARATION,
		'accounting/vat/test/DeclarationSave.t.php:testPeriodMustBeUpdatable' => self::NOT_READ,
		'accounting/vat/test/LiquidationAfterClosing.t.php:testTheClosingTransferReplacesTheLiquidation' => self::NOT_READ,
		'accounting/vat/test/OperationsFinancialYear.t.php:testAQuarterEndingInsideTheYearIsBookedInThatYear' => self::NOT_READ,
		'accounting/vat/test/OperationsFinancialYear.t.php:testAnAnnualDeclarationIsBookedInTheFollowingYear' => self::NOT_READ,
		'accounting/vat/test/OperationsFinancialYear.t.php:testNoOpenYearOnTheDayGivesNone' => self::NOT_READ,
		'accounting/vat/test/RawWithdrawal.t.php:testFormAndCerfa' => self::NOT_READ,
		'accounting/vat/test/VatCheckAccrual.t.php:testBalancesAcrossRegimes' => self::NOT_READ,
		'accounting/vat/test/VatCheckAccrual.t.php:testUnlinkedAcrossRegimes' => self::NOT_READ,
	];

	public function init(): void {

		foreach(array_unique(array_map(fn(string $key) => strtok($key, ':'), array_keys(self::DECLARED))) as $file) {

			$path = \dev\SentinelLib::getRoot().'/'.$file;

			if(is_file($path) === FALSE) {
				continue;
			}

			$tokens = \dev\SentinelLib::getTokens(file_get_contents($path));

			foreach(self::getFunctions($tokens) as [$opening]) {

				$method = self::getFunctionName($tokens, $opening);

				if(isset(self::DECLARED[$file.':'.$method])) {
					$this->addFoundKey('loop', $file, $method, $tokens[$opening][2]);
				}

			}

		}

	}

	public function testEveryDeclarationNamesAMethod(): void {
		$this->assertDeclared('loop', self::DECLARED, 'une boucle qui annonce un assujettissement à la TVA sans que la structure le porte');
	}

}
?>

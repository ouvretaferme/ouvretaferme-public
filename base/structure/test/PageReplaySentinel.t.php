<?php
namespace structure;

/**
 * Un test joue une page par l'outil commun, `replayPage()` ou `replayPost()` de `PageReplayFixture`, jamais par un
 * `Page::execute()` à lui ni par un appel à la fonction de la route (`$page['create']($data)`).
 *
 * Une aide écrite dans son fichier pose elle-même la méthode HTTP, `$_POST` et la personne en ligne, et rend ce qu'elle a
 * pensé à rendre : une structure restée ouverte, une requête à moitié posée sur un model ou une sortie non fermée passent
 * alors au cas suivant. L'outil rend tout, et ce qu'il corrige vaut pour chaque test qui l'emploie.
 *
 * L'inventaire est chacun de ces deux appels dans un fichier de `test/`, méthode `test*` comprise. Le compte déclaré ne peut
 * que baisser : qui reprend un fichier déclaré passe ses appels à l'outil et retire sa ligne. Un fichier renommé ou une aide
 * déplacée emporte la sienne. Ce que l'outil ne sait pas jouer s'y ajoute, par un paramètre et son cas dans
 * `PageReplay.t.php`.
 *
 * Hors de l'inventaire : l'outil lui-même, et les tests de `framework/`, qui ne dépendent d'aucun package de l'application.
 *
 * Ne voit pas une page jouée par `Page::run()`, par `\ModulePage::execute()`, par une requête HTTP ou dans une chaîne
 * remise à un second processus, un appel indirect (`[\Page::class, 'execute']`, `\Page::$method()`, une
 * `ReflectionMethod`), la clé d'une route entre guillemets doubles (`$page["create"]($data)`), ni sa fonction rangée
 * d'abord dans une variable (`$create = new \ReflectionFunction($page['create'])…`).
 *
 * Lancement : dev/test package=structure file=PageReplaySentinel
 */
class PageReplaySentinelTest extends \dev\SentinelTest {

	const RULE = 'replay';

	const TOOL = 'base/structure/test/PageReplayFixture.php';

	/** Les mots dont un seul fait lire un fichier : `execute` sans sa classe, qu'un retour à la ligne peut en séparer */
	const WORDS = ['execute', '[\'create\']'];

	const BY_HAND = [
		// Le corps que `replayPost()` remplace, resté là : ces trois fichiers étaient modifiés par une autre session le jour de la reprise
		'community/forum/test/Comment.t.php' => 2,
		'community/forum/test/Tag.t.php' => 2,
		'community/forum/test/UpdateClosed.t.php' => 1,
		// Ce que chaque fichier jouait à la main avant l'outil commun
		'accounting/account/test/AccountQueryNestedList.t.php' => 1,
		'accounting/account/test/AccountVatClass.t.php' => 1,
		'accounting/account/test/AncillaryRoute.t.php' => 1,
		'accounting/account/test/ConfigurationTaxReturnRof.t.php' => 1,
		'accounting/asset/test/Allocation.t.php' => 1,
		'accounting/asset/test/AttachTwin.t.php' => 1,
		'accounting/asset/test/CsvReset.t.php' => 1,
		'accounting/asset/test/DisposalFiscalPlan.t.php' => 1,
		'accounting/asset/test/ExpenseNestedList.t.php' => 1,
		'accounting/asset/test/QuickAcquisitionVat.t.php' => 1,
		'accounting/asset/test/ResumeDateConfigureAi.t.php' => 1,
		'accounting/asset/test/SaleFixture.t.php' => 1,
		'accounting/bank/test/BankAccountIban.t.php' => 1,
		'accounting/bank/test/CashflowAllocateGroup.t.php' => 1,
		'accounting/bank/test/CashflowAllocateRegime.t.php' => 1,
		'accounting/bank/test/CashflowMethodOwned.t.php' => 1,
		'accounting/bank/test/CashflowProofDeleted.t.php' => 1,
		'accounting/bank/test/SearchEmpty.t.php' => 1,
		'accounting/cash/test/CashAccountTransfer.t.php' => 1,
		'accounting/cash/test/ClosingEmpty.t.php' => 1,
		'accounting/cash/test/ClosingMonthOnly.t.php' => 1,
		'accounting/cash/test/ClosingPageData.t.php' => 1,
		'accounting/cash/test/OperationDeleted.t.php' => 1,
		'accounting/cash/test/PanelReader.t.php' => 1,
		'accounting/cash/test/ReconciliatePassLockOrder.t.php' => 1,
		'accounting/cash/test/RegisterAccountScript.t.php' => 1,
		'accounting/cash/test/RegisterCloseInactive.t.php' => 1,
		'accounting/cash/test/RegisterSaleCreate.t.php' => 1,
		'accounting/company/test/DiscoverType.t.php' => 1,
		'accounting/company/test/NatureAdmin.t.php' => 1,
		'accounting/company/test/PreaccountingPassForm.t.php' => 1,
		'accounting/fees/test/Fees.t.php' => 1,
		'accounting/financialYear/test/ArchiveRoute.t.php' => 1,
		'accounting/financialYear/test/CheckClosed.t.php' => 1,
		'accounting/financialYear/test/CloseReopened.t.php' => 1,
		'accounting/financialYear/test/CloseTestStructure.t.php' => 1,
		'accounting/financialYear/test/CreateConcurrent.t.php' => 1,
		'accounting/financialYear/test/Deletion.t.php' => 1,
		'accounting/financialYear/test/EntryBalanceBook.t.php' => 1,
		'accounting/financialYear/test/EntryBalanceBookSense.t.php' => 1,
		'accounting/financialYear/test/FecAttestation.t.php' => 1,
		'accounting/financialYear/test/FinancialYearGuards.t.php' => 1,
		'accounting/financialYear/test/ImportWithdraw.t.php' => 1,
		'accounting/financialYear/test/IncomeMicroBa.t.php' => 1,
		'accounting/financialYear/test/InventoryRight.t.php' => 1,
		'accounting/financialYear/test/ReopenRoute.t.php' => 1,
		'accounting/financialYear/test/Review.t.php' => 1,
		'accounting/financialYear/test/TrialClosedNotice.t.php' => 1,
		'accounting/financialYear/test/WriteRight.t.php' => 1,
		'accounting/invoicing/test/CashedAfterSending.t.php' => 1,
		'accounting/invoicing/test/ReasonRefused.t.php' => 1,
		'accounting/invoicing/test/SearchEmpty.t.php' => 1,
		'accounting/invoicing/test/StatusUnderway.t.php' => 1,
		'accounting/journal/test/JournalCodeCreateBilan.t.php' => 1,
		'accounting/journal/test/MicroBookFixture.t.php' => 1,
		'accounting/journal/test/OpeningFrozen.t.php' => 1,
		'accounting/journal/test/SearchEmpty.t.php' => 1,
		'accounting/journal/test/SelectAccountVatRate.t.php' => 1,
		'accounting/loan/test/DueByCashflow.t.php' => 1,
		'accounting/loan/test/Loan.t.php' => 1,
		'accounting/loan/test/OverviewSchedule.t.php' => 1,
		'accounting/loan/test/ReadingFixture.t.php' => 1,
		'accounting/loan/test/ReviewSchedule.t.php' => 1,
		'accounting/overview/test/ManagementFileLoans.t.php' => 1,
		'accounting/overview/test/ManagementFilePdf.t.php' => 1,
		'accounting/preaccounting/test/BankHistory.t.php' => 1,
		'accounting/preaccounting/test/BankSourceFixture.t.php' => 1,
		'accounting/preaccounting/test/EmptyNoTrace.t.php' => 1,
		'accounting/preaccounting/test/FecFixture.t.php' => 1,
		'accounting/projection/test/ProjectionFixture.t.php' => 1,
		'accounting/proof/test/ProofFixture.t.php' => 1,
		'accounting/proof/test/SalesImportDeposit.t.php' => 1,
		'accounting/proof/test/SearchEmpty.t.php' => 1,
		'accounting/thirdParty/test/ThirdPartyCountry.t.php' => 1,
		'accounting/thirdParty/test/ThirdPartySupplierVatOnPayment.t.php' => 1,
		'accounting/town/test/Assets.t.php' => 1,
		'accounting/town/test/Entry.t.php' => 1,
		'accounting/town/test/Sales.t.php' => 1,
		'accounting/town/test/Team.t.php' => 1,
		'accounting/training/test/FarmReset.t.php' => 1,
		'accounting/training/test/PlaceholderProposals.t.php' => 1,
		'accounting/vat/test/LegalGate.t.php' => 1,
		'base/dashboard/test/Flag.t.php' => 1,
		'base/dashboard/test/Landing.t.php' => 1,
		'base/dashboard/test/Pilotage.t.php' => 1,
		'base/dashboard/test/Preference.t.php' => 1,
		'base/entry/test/EntryFixture.t.php' => 1,
		'base/hr/test/Absence.t.php' => 1,
		'base/hr/test/Recap.t.php' => 1,
		'base/hr/test/Teammate.t.php' => 1,
		'base/mail/test/Customize.t.php' => 1,
		'base/mail/test/OptInByEmail.t.php' => 1,
		'base/media/test/MediaRefusedName.t.php' => 1,
		'base/network/test/Person.t.php' => 1,
		'base/network/test/Producer.t.php' => 1,
		'base/network/test/ProducerInvite.t.php' => 1,
		'base/note/test/Note.t.php' => 1,
		'base/note/test/NoteLinked.t.php' => 1,
		'base/note/test/Notebook.t.php' => 2,
		'base/note/test/Pdf.t.php' => 1,
		'base/note/test/Target.t.php' => 2,
		'base/portability/test/Code.t.php' => 1,
		'base/portability/test/RequestRight.t.php' => 1,
		'base/product/test/ProductDeleteCollection.t.php' => 1,
		'base/product/test/ProductUnitField.t.php' => 1,
		'base/sandbox/test/ChannelDelete.t.php' => 1,
		'base/sandbox/test/ChannelOpen.t.php' => 1,
		'base/sandbox/test/CopyOpen.t.php' => 1,
		'base/sandbox/test/CopyPurge.t.php' => 1,
		'base/sandbox/test/DemoWatch.t.php' => 1,
		'base/structure/test/ApiKeyPage.t.php' => 1,
		'base/structure/test/CommunityAddress.t.php' => 3,
		'base/structure/test/CommunityCreate.t.php' => 1,
		'base/structure/test/CommunityDashboard.t.php' => 1,
		'base/structure/test/CommunityDepartmentsUpdate.t.php' => 1,
		'base/structure/test/CommunityMenu.t.php' => 1,
		'base/structure/test/CommunityRoute.t.php' => 2,
		'base/structure/test/CommunityStartRoute.t.php' => 1,
		'base/structure/test/CommunityTemplateRoute.t.php' => 1,
		'base/structure/test/CompareFarm.t.php' => 1,
		'base/structure/test/CreateClosed.t.php' => 1,
		'base/structure/test/FarmsBatch.t.php' => 1,
		'base/structure/test/FeatureBeta.t.php' => 1,
		'base/structure/test/FeatureHr.t.php' => 1,
		'base/structure/test/InviteCollectionFixture.t.php' => 1,
		'base/structure/test/InviteFinished.t.php' => 1,
		'base/structure/test/LegalClosed.t.php' => 1,
		'base/structure/test/MailResendThrottle.t.php' => 1,
		'base/structure/test/MemberVisitor.t.php' => 1,
		'base/structure/test/Selector.t.php' => 1,
		'base/structure/test/SettingsRight.t.php' => 1,
		'base/structure/test/StructurePhone.t.php' => 1,
		'base/structure/test/StructureVisitable.t.php' => 1,
		'base/user/test/AccountClosed.t.php' => 1,
		'base/user/test/AdminWatch.t.php' => 1,
		'base/user/test/BanIpAdmin.t.php' => 1,
		'base/user/test/EmailAccess.t.php' => 1,
		'base/user/test/EmailAccessAdmin.t.php' => 1,
		'base/user/test/LoginExternal.t.php' => 1,
		'base/user/test/LoginForm.t.php' => 1,
		'base/user/test/Passage.t.php' => 1,
		'base/user/test/PasswordClosed.t.php' => 1,
		'base/user/test/ResetOnce.t.php' => 1,
		'base/user/test/ReturnInside.t.php' => 1,
		'base/user/test/SignUpRedirect.t.php' => 1,
		'base/user/test/SignUpSource.t.php' => 2,
		'base/user/test/UserAvatar.t.php' => 2,
		'base/user/test/UserAvatarUploadModeration.t.php' => 1,
		'base/user/test/UserAvatarUploadModerationAdmin.t.php' => 1,
		'base/user/test/UserAvatarUploadPhoto.t.php' => 1,
		'base/user/test/UserAvatarUploadScene.t.php' => 1,
		'base/user/test/UserAvatarUploadSkill.t.php' => 1,
		'commercialisation/amap/test/AmapFixture.t.php' => 2,
		'commercialisation/amap/test/Bureau.t.php' => 1,
		'commercialisation/amap/test/Customer.t.php' => 1,
		'commercialisation/amap/test/Flag.t.php' => 1,
		'commercialisation/amap/test/HomeDistribution.t.php' => 1,
		'commercialisation/amap/test/Producer.t.php' => 2,
		'commercialisation/amap/test/Referent.t.php' => 1,
		'commercialisation/amap/test/SaleCreatedInit.t.php' => 1,
		'commercialisation/amap/test/SubscriptionFixture.t.php' => 1,
		'commercialisation/external/test/DocumentFromProof.t.php' => 1,
		'commercialisation/external/test/ImportCommunity.t.php' => 1,
		'commercialisation/external/test/Waiting.t.php' => 1,
		'commercialisation/local/test/AmapHost.t.php' => 1,
		'commercialisation/local/test/BureauHost.t.php' => 1,
		'commercialisation/local/test/ListingFixture.t.php' => 1,
		'commercialisation/local/test/ListingHost.t.php' => 1,
		'commercialisation/local/test/ListingModeration.t.php' => 1,
		'commercialisation/local/test/Place.t.php' => 1,
		'commercialisation/local/test/ShopHost.t.php' => 1,
		'commercialisation/local/test/WebsiteTrap.t.php' => 1,
		'commercialisation/pass/test/PassFixture.t.php' => 1,
		'commercialisation/pass/test/UnitLocked.t.php' => 1,
		'commercialisation/payment/test/DateEnrollmentSaleRead.t.php' => 1,
		'commercialisation/payment/test/MarketPaymentPage.t.php' => 1,
		'commercialisation/payment/test/WalletEnableBalance.t.php' => 1,
		'commercialisation/quotation/test/CollectAsk.t.php' => 1,
		'commercialisation/quotation/test/CollectDelete.t.php' => 1,
		'commercialisation/quotation/test/CollectDepartmentScope.t.php' => 1,
		'commercialisation/quotation/test/CollectExclude.t.php' => 1,
		'commercialisation/quotation/test/CommunityDecor.t.php' => 1,
		'commercialisation/quotation/test/CommunityInvite.t.php' => 1,
		'commercialisation/quotation/test/CommunityMailCustomize.t.php' => 1,
		'commercialisation/quotation/test/CommunityMessage.t.php' => 1,
		'commercialisation/quotation/test/CommunityReport.t.php' => 2,
		'commercialisation/quotation/test/CommunitySettings.t.php' => 1,
		'commercialisation/quotation/test/Public.t.php' => 1,
		'commercialisation/quotation/test/ResponseRoute.t.php' => 1,
		'commercialisation/selling/test/AbsentElementPage.t.php' => 1,
		'commercialisation/selling/test/AnalyzeRights.t.php' => 1,
		'commercialisation/selling/test/BasketPage.t.php' => 1,
		'commercialisation/selling/test/Configuration.t.php' => 1,
		'commercialisation/selling/test/CreditNoteReference.t.php' => 1,
		'commercialisation/selling/test/CustomerStatusRights.t.php' => 1,
		'commercialisation/selling/test/Dashboard.t.php' => 1,
		'commercialisation/selling/test/InvoiceCreateSale.t.php' => 1,
		'commercialisation/selling/test/InvoiceCustomerDownload.t.php' => 1,
		'commercialisation/selling/test/InvoiceDownloadCollection.t.php' => 1,
		'commercialisation/selling/test/InvoiceMonthlyNestedList.t.php' => 1,
		'commercialisation/selling/test/InvoiceNetToPay.t.php' => 1,
		'commercialisation/selling/test/ItemDeleteCollection.t.php' => 1,
		'commercialisation/selling/test/ItemSchool.t.php' => 1,
		'commercialisation/selling/test/MarketClose.t.php' => 1,
		'commercialisation/selling/test/MarketDeviceChargeDelay.t.php' => 1,
		'commercialisation/selling/test/MarketDeviceFixture.t.php' => 1,
		'commercialisation/selling/test/MarketDeviceScreen.t.php' => 1,
		'commercialisation/selling/test/MarketDeviceSettings.t.php' => 1,
		'commercialisation/selling/test/MarketDeviceShellPage.t.php' => 1,
		'commercialisation/selling/test/MarketSaleLock.t.php' => 1,
		'commercialisation/selling/test/SaleAssociateShopRequired.t.php' => 1,
		'commercialisation/selling/test/SaleCatalogGroup.t.php' => 1,
		'commercialisation/selling/test/SaleCollectionAccept.t.php' => 1,
		'commercialisation/selling/test/SaleCreateOptions.t.php' => 1,
		'commercialisation/selling/test/SaleQuickDelivery.t.php' => 1,
		'commercialisation/shop/test/BasketDue.t.php' => 1,
		'commercialisation/shop/test/DateBatch.t.php' => 1,
		'commercialisation/shop/test/DateCollection.t.php' => 1,
		'commercialisation/shop/test/DateExport.t.php' => 1,
		'commercialisation/shop/test/DatePublic.t.php' => 1,
		'commercialisation/shop/test/InviteProducer.t.php' => 1,
		'commercialisation/shop/test/Public.t.php' => 1,
		'commercialisation/shop/test/SharePositions.t.php' => 1,
		'commercialisation/shop/test/SharedCardFixture.t.php' => 1,
		'commercialisation/shop/test/ShopAmapAccess.t.php' => 1,
		'commercialisation/shop/test/ShopEmbedScript.t.php' => 1,
		'commercialisation/shop/test/ShopFqn.t.php' => 2,
		'commercialisation/shop/test/ShopPageFixture.t.php' => 1,
		'commercialisation/shop/test/ShopStartFixture.t.php' => 1,
		'community/build/test/AccessRedirect.t.php' => 1,
		'community/build/test/Design.t.php' => 1,
		'community/build/test/Menu.t.php' => 1,
		'community/exploration/test/Aid.t.php' => 1,
		'community/exploration/test/Closed.t.php' => 2,
		'community/exploration/test/Library.t.php' => 1,
		'community/exploration/test/Map.t.php' => 1,
		'community/exploration/test/MapProducers.t.php' => 2,
		'community/exploration/test/Tool.t.php' => 1,
		'community/forum/test/AccountMenu.t.php' => 1,
		'community/forum/test/Attachment.t.php' => 1,
		'community/forum/test/BoardAccess.t.php' => 1,
		'community/forum/test/BoardNature.t.php' => 1,
		'community/forum/test/BoardProductions.t.php' => 2,
		'community/forum/test/BoardVisibility.t.php' => 3,
		'community/forum/test/ContributePublic.t.php' => 1,
		'community/forum/test/Discussion.t.php' => 1,
		'community/forum/test/DiscussionClosed.t.php' => 1,
		'community/forum/test/FarmCardClosed.t.php' => 1,
		'community/forum/test/FarmLink.t.php' => 1,
		'community/forum/test/FarmMemberCard.t.php' => 1,
		'community/forum/test/Figures.t.php' => 1,
		'community/forum/test/Forum.t.php' => 4,
		'community/forum/test/Indexing.t.php' => 1,
		'community/forum/test/IndexingFarmName.t.php' => 1,
		'community/forum/test/Itinerary.t.php' => 5,
		'community/forum/test/MemberFollow.t.php' => 2,
		'community/forum/test/MemberFollowFeed.t.php' => 2,
		'community/forum/test/MemberGroup.t.php' => 2,
		'community/forum/test/MemberMention.t.php' => 2,
		'community/forum/test/MentionFixture.t.php' => 1,
		'community/forum/test/Notice.t.php' => 1,
		'community/forum/test/PanelFixture.t.php' => 1,
		'community/forum/test/PanelOpen.t.php' => 1,
		'community/forum/test/PhotoFixture.t.php' => 1,
		'community/forum/test/Poll.t.php' => 2,
		'community/forum/test/ProductionsReturn.t.php' => 1,
		'community/forum/test/ProfileName.t.php' => 1,
		'community/forum/test/Quote.t.php' => 1,
		'community/forum/test/ReactionList.t.php' => 1,
		'community/forum/test/Reply.t.php' => 2,
		'community/forum/test/RoleIcon.t.php' => 1,
		'community/forum/test/Rubric.t.php' => 1,
		'community/forum/test/Rules.t.php' => 2,
		'community/forum/test/Search.t.php' => 2,
		'community/forum/test/Suspended.t.php' => 1,
		'community/forum/test/SuspendedMap.t.php' => 1,
		'community/forum/test/TagFilter.t.php' => 1,
		'community/forum/test/TeamSignature.t.php' => 1,
		'community/forum/test/TopicModeration.t.php' => 1,
		'community/forum/test/TopicPrivate.t.php' => 2,
		'community/forum/test/Visitor.t.php' => 2,
		'community/forum/test/VisitorProd.t.php' => 2,
		'community/forum/test/WaitingBeforeEntry.t.php' => 1,
		'community/moderation/test/Moderation.t.php' => 3,
		'community/moderation/test/ModerationAttachment.t.php' => 2,
		'community/moderation/test/ModerationGroup.t.php' => 2,
		'community/moderation/test/ModerationMail.t.php' => 2,
		'community/moderation/test/ReportAlert.t.php' => 1,
		'community/moderation/test/ReportStructure.t.php' => 1,
		'community/moderation/test/Sanction.t.php' => 3,
		'community/project/test/Application.t.php' => 2,
		'community/project/test/Contribution.t.php' => 1,
		'community/project/test/ProjectFixture.t.php' => 2,
		'connector/edi/test/Transmission.t.php' => 1,
		'connector/enableBanking/test/ConnectClosed.t.php' => 1,
		'connector/mcp/test/Mcp.t.php' => 1,
		'connector/pdp/test/ConnectClosed.t.php' => 1,
		'connector/pdp/test/ConnectRefusalMessage.t.php' => 1,
		'connector/pdp/test/StartUnverified.t.php' => 1,
		'connector/reading/test/ProofReadAgainScript.t.php' => 1,
		'connector/reading/test/ProofReadDownPayment.t.php' => 1,
		'connector/stripe/test/StripePartner.t.php' => 1,
		'connector/stripe/test/StripeRefundFixture.t.php' => 1,
		'connector/stripe/test/StripeRefundMenu.t.php' => 1,
		'connector/sumup/test/LinkWalletSumup.t.php' => 1,
		'connector/sumup/test/SumupCommissionStatus.t.php' => 1,
		'connector/sumup/test/SumupReconciliationCancel.t.php' => 1,
		'crop/plant/test/CommunityDefaultPlant.t.php' => 4,
		'crop/plant/test/CommunityGuard.t.php' => 1,
		'crop/plant/test/CommunityHomeVerb.t.php' => 1,
		'crop/plant/test/CommunityTabDefault.t.php' => 1,
		'crop/plant/test/ForecastComposition.t.php' => 1,
		'crop/plant/test/ForecastCreate.t.php' => 1,
		'crop/plant/test/ForecastExport.t.php' => 1,
		'crop/plant/test/ForecastHide.t.php' => 1,
		'crop/plant/test/ForecastPanel.t.php' => 1,
		'crop/plant/test/ForecastPrice.t.php' => 1,
		'crop/plant/test/ForecastQuick.t.php' => 1,
		'crop/plant/test/PlantSearch.t.php' => 1,
		'crop/plant/test/PlantStorage.t.php' => 1,
		'crop/sequence/test/SequenceSearch.t.php' => 1,
		'crop/series/test/BedSwapDeleted.t.php' => 1,
		'crop/series/test/ClosedSeriesWrite.t.php' => 1,
		'crop/series/test/ForecastSoldList.t.php' => 1,
		'crop/series/test/Nursery.t.php' => 4,
		'crop/series/test/PlaceBedGesture.t.php' => 1,
		'crop/series/test/PlaceFigures.t.php' => 1,
		'crop/series/test/PlaceGardenNamedPlot.t.php' => 1,
		'crop/series/test/PlaceRemove.t.php' => 1,
		'crop/series/test/PlaceSoilTaskWeeks.t.php' => 1,
		'crop/series/test/SeriesAssistantRoute.t.php' => 1,
		'crop/series/test/SeriesColumnsRoute.t.php' => 1,
		'crop/series/test/SeriesCreateRight.t.php' => 1,
		'crop/series/test/SeriesForecast.t.php' => 1,
		'crop/series/test/SeriesPlanQuick.t.php' => 1,
		'crop/series/test/SeriesPlanSheet.t.php' => 1,
		'crop/series/test/TimeWindowRoute.t.php' => 1,
		'crop/series/test/ViewRoute.t.php' => 1,
		'crop/series/test/WorkMoveTool.t.php' => 1,
		'internal/agent/test/ReadDoor.t.php' => 1,
		'internal/mycelium/test/Constat.t.php' => 1,
		'internal/mycelium/test/Error.t.php' => 1,
		'internal/mycelium/test/Head.t.php' => 1,
		'internal/mycelium/test/Health.t.php' => 1,
		'internal/mycelium/test/Order.t.php' => 1,
		'internal/mycelium/test/Report.t.php' => 1,
		'internal/yesterday/test/YesterdayOpen.t.php' => 1,
		'internal/yesterday/test/YesterdayServer.t.php' => 1,
		'livestock/animal/test/AnimalFixture.t.php' => 1,
		'main/learning/test/CourseRunDates.t.php' => 1,
		'main/learning/test/DateEnrollment.t.php' => 1,
		'main/learning/test/DateEnrollmentAnonymize.t.php' => 1,
		'main/learning/test/DateEnrollmentExternal.t.php' => 1,
		'main/learning/test/DatePublic.t.php' => 1,
		'main/learning/test/DateTestMail.t.php' => 1,
		'main/learning/test/Enrollment.t.php' => 1,
		'main/learning/test/FaqPage.t.php' => 1,
		'main/learning/test/HelpArticlesPage.t.php' => 2,
		'main/learning/test/LearningFixture.t.php' => 4,
		'main/learning/test/PublishReturn.t.php' => 1,
		'main/learning/test/Review.t.php' => 1,
		'main/learning/test/ReviewPublic.t.php' => 1,
		'main/learning/test/SupervisorStatus.t.php' => 1,
		'main/learning/test/ThemeAdmin.t.php' => 1,
		'main/main/test/CustomerProfile.t.php' => 1,
		'main/main/test/DocRedirect.t.php' => 1,
		'main/main/test/ErrorNotFoundCli.t.php' => 1,
		'main/main/test/HomeCommunity.t.php' => 1,
		'main/main/test/HomeNetworkCourses.t.php' => 1,
		'main/main/test/OrdersPage.t.php' => 1,
		'main/main/test/RefusedPage.t.php' => 1,
		'main/main/test/SandboxServer.t.php' => 1,
		'main/presentation/test/AccountingImport.t.php' => 1,
		'main/presentation/test/Aides.t.php' => 1,
		'main/presentation/test/Disclosure.t.php' => 1,
		'main/presentation/test/Newsletter.t.php' => 1,
		'main/presentation/test/Obligations.t.php' => 1,
		'main/presentation/test/Producers.t.php' => 1,
		'main/subscription/test/SubscriptionAmap.t.php' => 1,
		'main/subscription/test/SubscriptionCropPlanLock.t.php' => 1,
		'main/subscription/test/SubscriptionOffer.t.php' => 1,
		'main/subscription/test/SubscriptionTrial.t.php' => 1,
		'main/subscription/test/SubscriptionYesterday.t.php' => 1,
		'production/aid/test/Answer.t.php' => 1,
		'production/aid/test/Coverage.t.php' => 1,
		'production/aid/test/Flow.t.php' => 1,
		'production/aid/test/Network.t.php' => 1,
		'production/aid/test/Tool.t.php' => 1,
		'production/map/test/DecorObject.t.php' => 1,
		'production/map/test/DecorUpload.t.php' => 1,
		'production/map/test/DecorUploadModeration.t.php' => 1,
		'production/map/test/DrawConsole.t.php' => 7,
		'production/map/test/PlotGarden.t.php' => 1,
		'production/map/test/RotationYears.t.php' => 1,
		'production/map/test/ScenePublic.t.php' => 1,
		'production/map/test/SceneTeam.t.php' => 1,
		'production/planning/test/HarvestFixture.t.php' => 1,
		'production/toolbox/test/CompositionPanel.t.php' => 1,
		'production/toolbox/test/CompositionSale.t.php' => 2,
		'production/toolbox/test/CompositionSeasonShort.t.php' => 1,
		'production/toolbox/test/CompositionSpeciesAdd.t.php' => 1,
		'production/toolbox/test/Rights.t.php' => 1,
		'production/trial/test/Photo.t.php' => 1,
		'production/trial/test/Presentation.t.php' => 2,
		'production/trial/test/Rights.t.php' => 1,
		'production/trial/test/State.t.php' => 1,
		'production/trial/test/Synthesis.t.php' => 1,
		'production/trial/test/Value.t.php' => 1,
		'production/work/test/ActionCount.t.php' => 1,
	];

	public function init(): void {

		foreach($this->getPhpTokens(self::WORDS) as $file => $tokens) {

			if(
				str_contains($file, '/test/') and
				str_starts_with($file, 'framework/') === FALSE and
				$file !== self::TOOL
			) {
				$this->addFound(self::RULE, $file, self::findExecutions($tokens));
			}

		}

	}

	public function testPagesArePlayedByTheTool(): void {
		$this->assertRatchet(self::RULE, self::BY_HAND, 'page jouée par un `Page::execute()` ou un `$page[\'create\']()` écrit dans le test (le code fait foi : jouer la page par `replayPage()`, ou `replayPost()` pour un envoi de la personne en ligne, du trait `\structure\PageReplayFixture`, chargé par `require_once` depuis '.self::TOOL.' ; ce que l\'outil ne sait pas jouer s\'y ajoute, avec son cas dans PageReplay.t.php ; un fichier renommé ou une aide déplacée emporte sa ligne de la déclaration, dont le total ne monte pas)');
	}

	/** Chaque écriture est seule dans son fichier : le mot qui le fait lire doit s'y trouver, et pas seulement ses jetons. */
	public function testScanKnowsHowToFind(): void {

		foreach([
			'\Page::execute($pages, $data);',
			"\\Page::\n\texecute(\$pages, \$data);",
			'\Page ::execute($pages, $data);',
			'$run = fn() => \Page::execute($pages, $data);',
			'$page[\'create\']($data);',
			'array_column(\Page::all()[self::PAGE], NULL, \'name\')[\'index\'][\'create\'](new \stdClass());',
		] as $code) {
			$this->assertEquals([2], self::scan("<?php\n".$code), 'le balayage trouve `'.$code.'`');
		}

		foreach([
			'// \Page::execute($pages, $data);',
			'$code = \'\Page::execute($pages, $data);\';',
			'$this->replayPage(\'a/b\', \'c\', \'POST\', $eUser, []);',
			'\ModulePage::execute($pages);',
			'\Page::includeFile($path); $statement->execute();',
			'$this->callApi(\'POST\', $definition[\'create\'], body: []);',
			'$this->assertEquals([\'create\'], $types);',
		] as $code) {
			$this->assertEquals([], self::scan("<?php\n".$code), 'le balayage laisse `'.$code.'`');
		}

	}

	/** Les lignes trouvées dans un fichier qui ne contient que `$code`, comme `init()` les lit : le mot cherché, puis les jetons. */
	private static function scan(string $code): array {

		if(new \ReflectionMethod(\dev\SentinelTest::class, 'containsWord')->invoke(NULL, $code, self::WORDS) === FALSE) {
			return [];
		}

		return self::findExecutions(\dev\SentinelLib::getTokens($code));

	}

	/** @return int[] Les lignes des appels à `Page::execute()` et à la fonction d'une route */
	private static function findExecutions(array $tokens): array {

		$lines = [];

		foreach($tokens as $i => [, $text, $line]) {

			$call = match($text) {
				'Page', '\\Page' => ['::', 'execute', '('],
				'[' => ['\'create\'', ']', '('],
				default => NULL
			};

			if($call !== NULL and $call === [$tokens[$i + 1][1] ?? NULL, $tokens[$i + 2][1] ?? NULL, $tokens[$i + 3][1] ?? NULL]) {
				$lines[] = $line;
			}

		}

		return $lines;

	}

}
?>

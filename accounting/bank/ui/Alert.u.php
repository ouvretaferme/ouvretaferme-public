<?php
namespace bank;

Class AlertUi {

	public static function getError(string $fqn): mixed {

		// Ces refus parlent de l'année que l'écran affiche : la tenue se lit sur l'année que
		// StructureLib::load() pose sur la structure connectée. Ceux du rattachement parlent des écritures choisies,
		// et la reçoivent d'elles (`OperationLib::isCashReceiptsForAttach()`).
		return match($fqn) {

			'Annotation::text.empty' => s("Veuillez saisir votre annotation"),
			'Annotation::text.check' => s("Une annotation compte au plus {value} caractères.", \util\TextUi::number(\bank\Annotation::model()->getPropertyRange('text')[1])),

			'BankAccount::description.check' => s("Veuillez donner un nom à votre compte bancaire."),
			'BankAccount::description.duplicate' => s("Ce nom a déjà été donné à un compte bancaire, choisissez-en un autre ?"),
			'BankAccount::importRejected' => s("Le compte bancaire est créé, mais le fichier joint n'a pas pu être importé. Importez de nouveau un relevé OFX ou PDF depuis cette page."),
			'BankAccount::status.transition' => s("Ce compte bancaire ne peut pas être désactivé ou réactivé."),
			'BankAccount::iban.empty' => s("Indiquez l'IBAN du compte"),
			'BankAccount::iban.check' => s("IBAN incomplet"),
			'BankAccount::iban.checksum' => s("IBAN incorrect, vérifiez sa saisie"),
			'BankAccount::iban.duplicate' => s("Cet IBAN est déjà celui d'un autre compte bancaire."),
			'BankAccount::bic.check' => s("BIC incorrect, il compte 8 ou 11 lettres et chiffres"),
			'BankAccount::bic.required' => s("Indiquez le BIC du compte"),
			'BankAccount::paymentConfirmed.required' => s("Cochez la case pour confirmer la déclaration du compte aux impôts et le mandat remis à votre banque."),
			'BankAccount::accountNumber.checkIsBank' => s("Ce numéro de compte ne correspond pas à la banque. Le numéro doit commencer par {value}.", '<b>'.\account\AccountSetting::BANK_ACCOUNT_CLASS.'</b>'),
			'BankAccount::accountNumber.exists' => s("Aucun numéro de compte correspondant n'existe dans votre plan comptable, <link>créez-le</link> ou choisissez-en un autre !", ['link' => '<a href="'.\structure\StructureUi::urlFinancialYear().'/account:create" target="_blank">']),
			'BankAccount::accountNumber.generic' => s("Choisissez un sous-compte propre à ce compte bancaire, par exemple {value}.", '<b>'.\account\AccountSetting::DEFAULT_BANK_ACCOUNT_LABEL.'1</b>'),
			'BankAccount::accountNumber.taken' => s("Ce numéro de compte comptable est déjà celui d'un autre compte bancaire, ou il en est une subdivision. Choisissez-en un autre."),
			'BankAccount::accountNumber.linked' => s("Des écritures de ce compte bancaire sont validées, il n'est plus possible de modifier son numéro de compte comptable."),

			'Cashflow::allocate.noOperation' => s("Aucune opération n'a pu être enregistrée."),
			'Cashflow::allocate.supplierDebt' => function(\thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(), float $balance = 0.0, float $debit = 0.0) {

				if($eThirdParty->empty()) {
					return s("Il n'y a aucune facture ni dette à solder par ce règlement. Enregistrez d'abord la facture ou la dette à solder.");
				}

				$supplier = '<b>'.encode($eThirdParty['name']).'</b>';
				$link = '<a href="'.\structure\StructureUi::urlJournal().'/grand-livre?accountLabel='.\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS.'&thirdParty='.$eThirdParty['id'].'" target="_blank">';

				// Un règlement versé avant sa facture est le plus souvent un acompte, que la facture solde ensuite par le 401
				// (PCG, art. 1214-40) : passé en charge, il le serait une seconde fois à la facture

				if($balance < 0.0) {
					return s("Les règlements à {supplier} dépassent déjà de {excess} ses factures enregistrées. Enregistrez d'abord la facture qui correspond à ce règlement. Si c'est un acompte, une mensualité par exemple, attribuez-le au compte 4091, que vous solderez en enregistrant la facture. Consultez ses écritures au <link>grand livre</link>.", ['supplier' => $supplier, 'link' => $link, 'excess' => \util\TextUi::money(-$balance)]);
				}

				if($balance === 0.0) {
					return s("Les factures enregistrées de {supplier} sont déjà toutes réglées. Enregistrez d'abord la facture qui correspond à ce règlement. Si c'est un acompte, une mensualité par exemple, attribuez-le au compte 4091, que vous solderez en enregistrant la facture. Consultez ses écritures au <link>grand livre</link>.", ['supplier' => $supplier, 'link' => $link]);
				}

				return s("Il reste {balance} à régler à {supplier} sur ses factures enregistrées, moins que ce règlement de {debit}. Enregistrez d'abord la facture qui manque. Si la différence est un acompte, une mensualité par exemple, attribuez-la au compte 4091, que vous solderez en enregistrant la facture. Consultez ses écritures au <link>grand livre</link>.", ['supplier' => $supplier, 'link' => $link, 'balance' => \util\TextUi::money($balance), 'debit' => \util\TextUi::money($debit)]);

			},
			'Cashflow::writingAlert.all' => s("Cochez toutes les cases pour enregistrer quand même."),
			'Cashflow::writingAlert.bankLine' => fn(int $bankLines, bool $isGroup) => $isGroup ?
				p("Cochez la case si l'écriture déjà au journal ne correspond à aucune de ces opérations bancaires.", "Cochez la case de chaque écriture déjà au journal qui ne correspond à aucune de ces opérations bancaires.", $bankLines) :
				p("Cochez la case si l'écriture déjà au journal ne correspond pas à l'opération bancaire.", "Cochez la case de chaque écriture déjà au journal qui ne correspond pas à l'opération bancaire.", $bankLines),
			'Cashflow::writingAlert.check' => s("Cochez la case, ou changez le compte de l'opération."),
			'Cashflow::writingAlert.openInvoiceDocument' => fn(\thirdParty\ThirdParty $eThirdParty, \journal\Operation $eOperation) => match($eOperation['type']) {
				\journal\Operation::CREDIT => s("La facture {document} du fournisseur {supplier} est déjà au journal et reste à régler. Si cette opération la règle, attribuez l'opération au compte du fournisseur. Si elle règle une autre facture qui a le même numéro, complétez le numéro de pièce, avec le mois par exemple.", ['document' => encode($eOperation['document']), 'supplier' => encode($eThirdParty['name'])]),
				\journal\Operation::DEBIT => s("L'avoir {document} du fournisseur {supplier} est déjà au journal et reste à rembourser. Si cette opération le rembourse, attribuez l'opération au compte du fournisseur. Si elle rembourse un autre avoir qui a le même numéro, complétez le numéro de pièce, avec le mois par exemple.", ['document' => encode($eOperation['document']), 'supplier' => encode($eThirdParty['name'])]),
			},
			'Cashflow::writingAlert.proofInvoiceYear' => fn(\proof\Proof $eProof) => s("Le justificatif rattaché est daté du {date}, dans un exercice précédent encore ouvert. Enregistrez-le d'abord depuis sa fiche, puis attribuez cette opération au compte du fournisseur.", ['date' => \util\DateUi::numeric($eProof['date'])]),
			'Cashflow::allocate.allocated' => s("Cette opération bancaire est déjà enregistrée en comptabilité. Rechargez la page pour la voir à jour."),
			'Cashflow::allocate.reconciliated' => s("Cette opération bancaire est déjà rapprochée. Rechargez la page pour la voir à jour."),
			'Cashflow::allocate.deleted' => s("Cette opération bancaire est supprimée. Rechargez la page pour la voir à jour."),
			'Cashflow::missingTreatment.check' => s("Choisissez comment passer cette dépense sans justificatif."),
			'Cashflow::allocateGroup.tooSmall' => s("Sélectionnez au moins deux opérations bancaires à regrouper dans une même écriture."),
			'Cashflow::allocateGroup.paymentMethod' => s("Veuillez sélectionner un moyen de paiement."),
			'Cashflow::allocateGroup.unbalanced' => s("Le total de vos écritures doit être égal au total des opérations bancaires regroupées."),
			'Cashflow::allocateGroup.assetSplit' => s("Les opérations regroupées ont des dates différentes. Saisissez cette immobilisation depuis une seule d'entre elles."),
			'Cashflow::status.restored' => s("Une opération restaurée revient en attente d'écriture."),
			'Cashflow::suggestedMethod.check', 'Cashflow::suggestedMethod.owned' => s("Choisissez un moyen de paiement dans la liste."),
			'Cashflow::internal' => s("Une erreur interne est survenue."),
			'Cashflow::similarUnavailable' => s("Cette opération a changé depuis l'ouverture de la liste et ne peut plus servir de point de départ. Choisissez-en une autre ou une trame."),
			'Cashflow::deallocateLocked' => s("Ces écritures ne peuvent plus être modifiées, ni dissociées de l'opération bancaire. Passez la correction dans une nouvelle écriture."),
			'Cashflow::reconciled' => s("Cette opération bancaire est déjà rapprochée. Rechargez la page pour la voir à jour."),
			'Cashflow::noSelectedOperation' => s("Sélectionnez au moins une écriture à rattacher."),
			'Cashflow::thirdPartyRequiredForAttach' => s("Indiquez le tiers lié à cette opération."),
			'Cashflow::operationsRequiredForAttach' => s("Sélectionnez au moins une écriture."),
			'Cashflow::operationsRegisterForAttach' => fn(\cash\Register $eRegister, \journal\Operation $eOperation) => \cash\RegisterUi::getAccountHeld($eRegister, $eOperation['accountLabel']).' '.s("L'écriture du {value} ne peut donc pas être rattachée à une opération bancaire.", \util\DateUi::numeric($eOperation['date'])),
			'Cashflow::operationsFinancialYearForAttach' => fn(bool $isCashReceipts) => $isCashReceipts ?
				s("Choisissez une opération bancaire et des écritures de la même année.") :
				s("Choisissez une opération bancaire et des écritures du même exercice comptable."),
			'Cashflow::operationsClosedForAttach' => fn(bool $isCashReceipts) => $isCashReceipts ?
				s("Ces écritures appartiennent à une année clôturée et ne peuvent plus être rattachées à une opération bancaire.") :
				s("Ces écritures appartiennent à un exercice comptable clôturé et ne peuvent plus être rattachées à une opération bancaire."),
			'Cashflow::register.check' => s("Sélectionnez un cahier de caisse dans la liste."),
			'Cashflow::proofStatus.check' => s("Choisissez si un justificatif manque ou n'est pas requis."),
			'Cashflow::proofStatus.justified' => s("Cette opération bancaire a déjà un justificatif."),
			'Cashflow::proofReason.check', 'Cashflow::proofReason.required' => s("Choisissez un motif."),
			'Cashflow::proofReasonText.check' => s("La raison est trop longue."),
			'Cashflow::proofReasonText.required' => s("Indiquez pourquoi le justificatif manque."),

			'EmptyPeriod::endDate.gap' => s("Cette période ne correspond plus à une période sans import du compte. Rechargez la page pour voir les périodes à jour."),

			'Import::ofxFormat' => s("Votre fichier ne semble pas être au format OFX."),
			'Import::ofxMissing' => s("Aucun fichier n'a été reçu, veuillez sélectionner un fichier OFX."),
			'Import::ofxSeveralBankId' => s("Le fichier à importer provient de plusieurs banques différentes, veuillez en importer un avec une seule banque d'origine."),
			'Import::ofxSeveralAccountId' => s("Le fichier à importer contient plusieurs comptes bancaires différents, veuillez en importer un avec des opérations provenant d'un seul compte bancaire."),
			'Import::ofxSize' => s("Votre import ne peut pas excéder 1 Mo, merci de réduire la taille de votre fichier."),
			'Import::ofxDate' => s("Aucune date lisible dans ce fichier, il ne peut pas être importé. Si vous l'avez obtenu en convertissant un relevé PDF, demandez plutôt un fichier OFX à votre banque."),
			'Import::pdfFormat' => fn(string $filename) => s("Le fichier <i>{name}</i> n'est ni un relevé PDF ni un fichier OFX.", ['name' => encode($filename)]),
			'Import::pdfSize' => fn(int|string $size) => s("{size}, au-delà de {max}", ['size' => \util\TextUi::size($size), 'max' => \util\TextUi::size(\bank\BankSetting::IMPORT_PDF_SIZE_MAX)]),
			'Import::pdfRealService' => fn(string $filename) => s("Vous ne pouvez importer que des fichiers OFX dans une structure de formation, <i>{name}</i> n'a donc pas été déposé.", ['name' => encode($filename)]),
			'Import::pdfTest' => fn(string $filename) => s("Vous ne pouvez pas importer de relevé PDF dans une structure de test, <i>{name}</i> n'a donc pas été déposé.", ['name' => encode($filename)]),
			'Import::pdfImported' => fn(string $filename) => s("Le relevé <i>{name}</i> est déjà déposé sur ce compte.", ['name' => encode($filename)]),
			'Import::pdfLocked' => fn(string $filename) => s("Le fichier <i>{name}</i> est protégé par un mot de passe.", ['name' => encode($filename)]),
			'Import::pdfSent' => fn(string $filename) => s("Le fichier <i>{name}</i> n'a pas pu être envoyé. Déposez-le de nouveau.", ['name' => encode($filename)]),
			'Import::pdfUnreadable' => fn(string $filename) => s("Le fichier <i>{name}</i> n'a pas pu être lu. Téléchargez de nouveau le relevé depuis votre banque, il est peut-être incomplet.", ['name' => encode($filename)]),
			'Import::pdfPages' => fn(string $filename) => s("Le fichier <i>{name}</i> dépasse {value} pages.", ['name' => encode($filename), 'value' => \bank\BankSetting::IMPORT_PDF_PAGES_MAX]),
			'Import::pdfFiles' => fn(string $filename) => s("{value} relevés sont déjà en cours de lecture sur ce compte. Déposez <i>{name}</i> quand leur lecture sera finie.", ['name' => encode($filename), 'value' => \bank\BankSetting::IMPORT_PDF_FILES_MAX]),
			'Import::pdfBatch' => s("Déposez au plus {value} relevés PDF à la fois.", \bank\BankSetting::IMPORT_PDF_FILES_MAX),
			'Import::ofxBatch' => fn(string $filename) => s("Importez le fichier OFX <i>{name}</i> seul, sans autre fichier.", ['name' => encode($filename)]),
			'Import::ofxError' => s("Une erreur est survenue lors de l'import de votre fichier. Est-ce bien un fichier OFX ?"),
			'Import::ofxEmpty' => s("Ce fichier ne contient aucun mouvement. Vérifiez la période choisie lors du téléchargement dans votre banque."),
			'Import::nothingImported' => s("Aucun mouvement n'a été importé, n'avez-vous pas déjà importé ce fichier ?"),
			'Import::pendingClosed' => s("Un de ces mouvements correspond à une opération supprimée, à une date déjà clôturée. Il ne peut plus être importé, ignorez-le."),
			'Import::account.check' => s("Choisissez un compte existant"),
			'Import::account.active' => s("Ce compte bancaire est désactivé, choisissez-en un autre."),
			'Import::bankAccountInconsistency' => s("Le numéro de compte détecté dans cet import ne correspond pas au numéro de compte habituel."),

			'Reconciliation::concurrent' => s("Un autre rapprochement ou un autre règlement est arrivé au même instant, et le vôtre n'a pas été enregistré. Recommencez-le."),
			'Reconciliation::amount.check' => s("Indiquez un montant valide."),
			'Reconciliation::amount.positive' => s("Indiquez un montant supérieur à zéro."),
			'Reconciliation::amount.settles' => s("Ce règlement est plus élevé que ce qui reste à rapprocher sur l'opération bancaire. Rapprochez-le pour tout ce reste."),
			'Reconciliation::amount.overpaid' => s("Ce montant dépasse ce qui reste à payer sur la vente ou la facture. Réduisez-le, ou indiquez tout ce qui reste à rapprocher sur l'opération bancaire, le surplus devient alors un trop-perçu."),
			'Reconciliation::amount.refund' => s("Le montant dépasse ce qui reste à rembourser au client ou ce qui reste à rapprocher sur l'opération bancaire."),
			'Reconciliation::amount.tooHigh' => s("Le montant ne peut pas excéder celui de la vente ou de la facture choisie."),
			'Reconciliation::creditNotes.check' => s("Un avoir coché ne peut pas être déduit de cette opération bancaire."),
			'Reconciliation::creditNotes.document' => s("Choisissez dans « Rapprocher avec » la vente ou la facture dont vous déduisez l'avoir."),
			'Reconciliation::others.check' => s("Une des lignes cochées ne peut pas être rapprochée de cette opération bancaire."),
			'Reconciliation::others.creditNotes' => s("Vous ne pouvez déduire un avoir que d'une vente ou d'une facture cochée seule."),
			'Reconciliation::others.duplicate' => s("Le même document est coché deux fois."),
			'Reconciliation::others.compensation' => s("Vous ne pouvez pas rapprocher un avoir en même temps que d'autres lignes. Cochez-le seul."),
			'Reconciliation::others.refund' => s("Cochez seule la vente ou la facture dont vous remboursez le trop-perçu."),
			'Reconciliation::others.whole' => s("Quand vous cochez plusieurs lignes, rapprochez tout ce qui reste à payer sur chacune. Pour un montant partiel, cochez-en une seule."),
			'Reconciliation::others.tooHigh' => s("Les lignes cochées dépassent ce qui reste à rapprocher sur cette opération bancaire."),
			'Reconciliation::others.commission' => s("Le virement et la commission du justificatif d'achat rattaché n'égalent pas ce qui reste à payer sur la vente ou la facture choisie."),
			'Reconciliation::others.commissionPaymentEntered' => s("Un règlement non rapproché est déjà saisi sur la vente ou la facture choisie, sans la commission du justificatif d'achat rattaché. Supprimez ce règlement, un autre sera créé avec la commission lors du rapprochement."),
			'Reconciliation::others.commissionThirdParty' => s("Le justificatif d'achat rattaché à cette opération bancaire vient d'un autre tiers que le client de la vente ou de la facture choisie."),
			'Reconciliation::cashflow.check', 'Reconciliation::cashflow.exists' => s("L'opération bancaire à rapprocher est introuvable."),
			'Reconciliation::invoice.check', 'Reconciliation::invoice.source' => s("Veuillez choisir une facture à rapprocher."),
			'Reconciliation::invoicing.check', 'Reconciliation::invoicing.source' => s("Veuillez choisir une facture électronique à rapprocher."),
			'Reconciliation::sale.check', 'Reconciliation::sale.source' => s("Veuillez choisir une vente à rapprocher."),
			'Reconciliation::sale.passWallet' => s("Le client règle cet abonnement par sa cagnotte, à chaque livraison faite."),
			'Reconciliation::sale.direction', 'Reconciliation::invoice.direction', 'Reconciliation::invoicing.direction' => s("Ce document ne va pas dans le sens de cette opération bancaire : seul un avoir peut venir en déduction."),
			'Reconciliation::cashflow.stripe' => s("Rapprochez un versement Stripe depuis le cahier de caisse Stripe, pas depuis une vente ou une facture."),
			'Reconciliation::cashflow.accounted' => s("Vous ne pouvez plus rattacher de facture électronique à l'écriture de cette opération bancaire."),
			'Reconciliation::invoicing.accounted' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Cette facture électronique est déjà rapprochée ou dans le livre.") :
				s("Cette facture électronique est déjà rapprochée ou comptabilisée."),
			'Reconciliation::amount.accounted' => s("Ni le règlement ni le reste à payer de cette facture électronique ne correspondent au montant de l'opération bancaire."),
			'Reconciliation::payment.check', 'Reconciliation::payment.reconcilable' => s("Ce règlement ne peut pas être rapproché de cette opération bancaire."),
			'Reconciliation::paymentMethod.check', 'Reconciliation::paymentMethod.known' => s("Veuillez sélectionner un moyen de paiement."),
			'Reconciliation::paymentMethod.online' => s("Rapprochez un versement Stripe depuis le cahier de caisse Stripe, pas depuis une vente ou une facture."),
			'Reconciliation::source.check', 'Reconciliation::source.allowed' => s("Veuillez sélectionner l'élément à rapprocher dans la liste."),
			'Reconciliation::cashflow.selected' => s("Cochez au moins une opération bancaire à rapprocher du règlement."),
			'Reconciliation::cashflow.reconcilable' => s("Une des opérations bancaires cochées ne peut pas être rapprochée de ce règlement."),
			'Reconciliation::cashflow.tooHigh' => s("Les opérations bancaires cochées dépassent le règlement."),
			'Reconciliation::cashflow.settled' => s("Les opérations bancaires plus anciennes soldent déjà le règlement, décochez la plus récente."),
			'Reconciliation::cashflow.selectedOne' => s("Choisissez une opération bancaire."),
			'Reconciliation::payment.split' => s("Ce règlement ne peut pas être rapproché de ces opérations bancaires."),

			'Statement::periodStart.check' => s("Indiquez la date de début"),
			'Statement::periodEnd.check' => s("Indiquez la date de fin"),
			'Statement::periodEnd.consistency' => s("La date de fin ne peut pas être antérieure à la date de début"),
			'Statement::periodEnd.tooMany' => s("Le relevé ne peut pas dépasser {value} opérations. Réduisez la période pour le télécharger.", \util\TextUi::number(\bank\BankSetting::STATEMENT_MAX)),

			'EnableBanking::notConfigured' => s("La connexion avec votre banque n'est pas configurée. Veuillez contacter le support."),
			'EnableBanking::jwtFailed' => s("La connexion avec votre banque a échoué. Veuillez contacter le support."),
			'EnableBanking::requestFailed' => s("La connexion avec votre banque a échoué. Vérifiez votre connexion et réessayez."),
			'EnableBanking::unauthorized' => s("L'accès à votre banque a été refusé. Veuillez reconnecter votre compte."),
			'EnableBanking::httpError' => s("Votre banque a retourné une erreur. Veuillez réessayer ultérieurement."),
			'EnableBanking::rateLimited' => s("Votre banque n'accepte plus de lecture de ce compte aujourd'hui. Réessayez demain, l'import automatique du matin reprendra aussi les opérations manquantes."),
			'EnableBanking::serviceRateLimited' => s("Le partenaire bancaire de Ouvretaferme reçoit trop de demandes. Réessayez dans quelques minutes."),
			'EnableBanking::invalidJson' => s("Votre banque a retourné une erreur. Veuillez réessayer ultérieurement."),
			'EnableBanking::authorizationFailed' => s("L'autorisation d'accès à votre banque a échoué. Veuillez réessayer."),
			'EnableBanking::authorizationDenied' => s("La connexion avec votre banque n'a pas été autorisée. Vous pouvez la relancer depuis les paramétrages du compte."),
			'EnableBanking::authorizationUnavailable' => s("Votre banque ou le partenaire bancaire de Ouvretaferme n'a pas pu finaliser la connexion. Réessayez dans quelques minutes."),
			'EnableBanking::invalidState' => s("Le lien de connexion avec votre banque est invalide ou a expiré."),
			'EnableBanking::unknownStructure' => s("La structure associée à cette banque est introuvable."),
			'EnableBanking::unknownAccount' => s("Le compte bancaire associé à cette connexion est introuvable."),
			'EnableBanking::alreadyConnected' => s("Ce compte bancaire est déjà connecté sur {siteName}."),
			'EnableBanking::inactiveAccount' => s("Ce compte bancaire a été désactivé, il ne peut plus être connecté à votre banque."),
			'EnableBanking::noSessionId', 'EnableBanking::noValidUntil' => s("Impossible de se connecter avec votre banque. Veuillez réessayer."),
			'EnableBanking::noAccounts' => s("Aucun compte bancaire n'a été retourné par votre banque."),
			'EnableBanking::noMatchingAccount' => s("Aucun compte bancaire correspondant n'a pu être identifié. Veuillez réessayer."),
			'EnableBanking::connectionLost' => s("La connexion à votre compte bancaire a été perdue. Veuillez l'autoriser à nouveau depuis les paramétrages du compte."),
			'EnableBanking::notConnected' => s("Votre banque n'est pas connectée, veuillez le faire depuis les paramétrages du compte."),
			'BankAccount::aspspName.check', 'BankAccount::aspspName.known' => s("Veuillez sélectionner une banque dans la liste."),
			'BankAccount::aspspName.unknown' => s("Le partenaire bancaire de Ouvretaferme ne reconnait plus cette banque. Choisissez-la de nouveau dans la liste, et contactez l'équipe de Ouvretaferme si le problème persiste."),
			'BankAccount::enableBankingImportFrom.check' => s("Veuillez indiquer la première date à partir de laquelle importer les opérations bancaires."),
			'BankAccount::enableBankingImportFrom.future' => s("L'import ne peut pas commencer à une date future."),
			'BankAccount::enableBankingImportFrom.overlap' => s("Choisissez la date de votre dernière opération importée, ou une date plus récente."),

			default => null,
		};

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'Cashflow::allocated' => s("Les écritures ont bien été attribuées."),
			'Cashflow::allocatedGroup' => s("Les écritures ont bien été créées et rattachées à toutes les opérations bancaires sélectionnées."),
			'Cashflow::allocatedRejection' => s("Les écritures ont bien été attribuées. S'il s'agit d'un règlement rejeté, la TVA de la facture est toujours déduite. Indiquez alors le numéro de cette facture dans la pièce comptable, avec une ligne par facture si vous en aviez payé plusieurs à la fois."),
			'Cashflow::allocatedGroupRejection' => s("Les écritures ont bien été créées et rattachées à toutes les opérations bancaires sélectionnées. S'il s'agit d'un règlement rejeté, la TVA de la facture est toujours déduite. Indiquez alors le numéro de cette facture dans la pièce comptable, avec une ligne par facture si vous en aviez payé plusieurs à la fois."),
			'Cashflow::copied' => s("Les écritures ont bien été copiées à l'identique."),
			'Cashflow::cashCreated' => s("L'opération bancaire a bien été importée dans le cahier de caisse sélectionné."),
			'Cashflow::walletCreated' => s("L'opération bancaire a bien été ajoutée dans la cagnotte du client."),
			'Cashflow::deallocated.delete' => s("L'opération bancaire a bien été dissociée et les écritures supprimées."),
			'Cashflow::deallocated.dissociate' => s("L'opération bancaire a bien été dissociée des écritures."),
			'Cashflow::deleted' => s("L'opération bancaire a bien été supprimée."),
			'Cashflow::undeleted' => s("L'opération bancaire a bien été remise."),
			'Cashflow::attached' => s("L'opération bancaire a bien été rattachée !"),
			'Cashflow::proofNotRequired' => s("L'opération bancaire est marquée sans justificatif requis."),
			'Cashflow::proofMissing' => s("L'opération bancaire est marquée justificatif manquant."),
			'Cashflow::proofUnmarked' => s("La marque de l'opération bancaire est retirée."),

			'Import::full' => s("L'import de votre relevé bancaire a bien été effectué !"),
			'Import::partial' => s("L'import de votre relevé bancaire a bien été partiellement effectué, consultez l'import pour plus de détails."),
			'Import::deleted' => s("L'import a bien été supprimé."),
			'Import::createdAndAccountSelected' => s("L'import de votre relevé bancaire a bien été réalisé, et le compte bancaire paramétré."),

			'BankAccount::deleted' => s("Le compte bancaire et les opérations bancaires associées ont bien été supprimés."),
			'BankAccount::updated' => s("Le compte bancaire a bien été mis à jour."),
			'BankAccount::deactivated' => s("Le compte bancaire a bien été désactivé."),
			'BankAccount::reactivated' => s("Le compte bancaire a bien été réactivé."),
			'BankAccount::created' => s("Le compte bancaire a bien été créé."),
			'BankAccount::createdReading' => s("Le compte bancaire a bien été créé, et son relevé est en cours de lecture."),

			'Reconciliation::created' => s("Le rapprochement bancaire a bien été enregistré."),
			'Reconciliation::createdCommission' => s("Le rapprochement bancaire a bien été enregistré. Rattachez le justificatif de la commission pour solder la vente."),
			'Reconciliation::deleted' => s("Le rapprochement bancaire sélectionné a bien été annulé."),

			'Suggestion::calculated' => s("Les rapprochements bancaires de cette opération bancaire ont bien été calculés."),

			'EnableBanking::connected' => s("Votre compte bancaire est bien connecté."),
			'EnableBanking::stillConnected' => s("Votre banque répond de nouveau, vos opérations bancaires viennent d'être mises à jour."),
			'EnableBanking::refreshed' => s("Les opérations et le solde de votre compte bancaire ont été actualisés."),
			'EnableBanking::revoked' => s("L'accès à ce compte bancaire a bien été révoqué."),
			'EnableBanking::selectionFailed' => s("Le compte bancaire choisi n'a pas pu être connecté. Veuillez relancer la connexion depuis les paramétrages du compte."),

			default => null,

		};


	}

}

?>

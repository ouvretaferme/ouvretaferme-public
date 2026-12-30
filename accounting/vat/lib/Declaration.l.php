<?php
namespace vat;

Class DeclarationLib extends DeclarationCrud {

	/**
	 * Seule la demande de remboursement se construit : le formulaire est recalculé, jamais construit
	 * (saveCerfa()). Le montant se saisit dans le panneau mais s'enregistre avec le formulaire, refundAmount
	 * est donc contrôlé sans être écrit. L'événement précède le montant, dont il lève le minimum, et le
	 * mode de remboursement précède le compte, qu'il rend facultatif.
	 */
	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['refundEvent', 'refundEventDate', 'refundAmount', 'refundApplicant', 'refundQuality', 'refundMethod', 'refundBankAccount', 'refundPlace'];
	}

	/**
	 * L'IBAN n'est demandé que pour un versement sur un compte dont on ne le connaît pas encore : le compte
	 * construit est à écrire avec la demande, un compte vide qu'il n'y a rien à écrire.
	 */
	public static function buildRefundIban(Declaration $e, array $input): \bank\BankAccount {

		if(
			$e['refundMethod'] !== Declaration::BANK or
			$e['refundBankAccount']->empty() or
			$e['refundBankAccount']['iban'] !== NULL
		) {
			return new \bank\BankAccount();
		}

		$eBankAccount = $e['refundBankAccount'];
		$eBankAccount->build(['iban'], $input);

		return $eBankAccount;

	}

	/**
	 * Une demande ne désigne plus un compte bancaire supprimé. Elle garde l'IBAN figé à son enregistrement,
	 * qui est celui qu'elle déclare. Écriture de masse, donc un tableau et non l'élément.
	 */
	public static function dissociateBankAccount(\bank\BankAccount $eBankAccount): void {

		Declaration::model()
			->whereRefundBankAccount($eBankAccount)
			->update([
				'refundBankAccount' => new \bank\BankAccount()
			]);

	}

	/**
	 * La demande et l'IBAN qu'elle a fait saisir sur le compte bancaire, dans la même transaction : un IBAN
	 * seul n'a rien à faire sur le compte si la demande qui l'a demandé n'est pas enregistrée.
	 */
	public static function updateRefund(Declaration $e, array $properties, \bank\BankAccount $eBankAccountIban = new \bank\BankAccount()): void {

		// refundAmount n'est pas une colonne : le journal ne connaît le montant demandé que par le build
		$e->expects(['refundAmount']);

		$properties = array_values(array_diff($properties, ['refundAmount']));

		// L'IBAN et le BIC sont figés sur la demande : le compte peut en changer ou disparaître, la demande déposée non (R-84)
		[$e['refundIban'], $e['refundBic']] = match($e['refundMethod']) {
			Declaration::BANK => [$e['refundBankAccount']['iban'], $e['refundBankAccount']['bic']],
			Declaration::IMPUTATION => [NULL, NULL],
		};

		$e['refundAt'] = new \Sql('NOW()');
		$properties[] = 'refundIban';
		$properties[] = 'refundBic';
		$properties[] = 'refundAt';

		Declaration::model()->beginTransaction();

			// Une demande modifiée pendant l'envoi changerait ce que les impôts sont en train de lire
			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->acceptRefund() === FALSE) {
				self::refuseLocked($eDeclarationLocked);
				return;
			}

			self::update($e, $properties);

			// Seule une première demande cite des factures (R-86)
			if(
				in_array('refundFirst', $properties) and
				$e['refundFirst'] !== TRUE
			) {
				DeclarationProofLib::deleteByDeclaration($e);
			}

			if($eBankAccountIban->notEmpty()) {
				\bank\BankAccountLib::update($eBankAccountIban, ['iban']);
			}

		Declaration::model()->commit();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_REFUND_REQUEST, [
			'declaration' => $e,
			'amount' => $e['refundAmount'],
			'method' => $e['refundMethod'],
		]);

	}

	public static function getAll(array $froms): \Collection {

		if(empty($froms)) {
			return new \Collection();
		}

		return Declaration::model()
			->select(Declaration::getSelection())
			->whereFrom('IN', $froms)
			->getCollection(index: 'from');

	}

	/**
	 * Déclarations correspondant aux périodes affichées, et non à un exercice : l'écran présente
	 * les périodes de l'exercice sélectionné et du précédent, une déclaration annuelle étant
	 * toujours à faire sur l'exercice clos.
	 */
	public static function getHistory(array $froms): \Collection {

		if($froms === []) {
			return new \Collection();
		}

		return Declaration::model()
			->select(Declaration::getSelection())
			->whereFrom('IN', $froms)
			->sort(['updatedAt' => SORT_DESC])
			->getCollection();

	}

	public static function getByDates(string $from, string $to): Declaration {

		return Declaration::model()
			->select(Declaration::getSelection())
			->whereFrom($from)
			->whereTo($to)
			->get();

	}

	public static function getPrevious(Declaration $eDeclaration): Declaration {

		return Declaration::model()
			->select(Declaration::getSelection())
			->whereTo(date('Y-m-d', strtotime($eDeclaration['from'].' - 1 day')))
			->get();

	}

	/**
	 * La première déclaration déposée dans Ouvretaferme, dont le début borne ce qu'une période non
	 * déclarée peut encore reprendre (`VatLib::getSearchForPeriod()`).
	 */
	public static function getFirstDeclared(): Declaration {

		return Declaration::model()
			->select(['id', 'from'])
			->whereStatus('!=', Declaration::DRAFT)
			->sort(['from' => SORT_ASC])
			->get();

	}

	/**
	 * Les déclarations déposées dont la période touche l'intervalle, dans l'ordre de leurs périodes.
	 *
	 * Lues par leurs dates et non par leur exercice de rattachement : une déclaration couvre une
	 * période, et c'est cette période que le découpage ne doit pas redécouper, même quand la
	 * déclaration a été rattachée à l'exercice voisin. `DRAFT` est le seul statut qui ne soit pas
	 * déposé (vat.yml).
	 */
	public static function getDeclaredBetween(string $from, string $to): \Collection {

		return Declaration::model()
			->select(['id', 'from', 'to', 'limit'])
			->whereFrom('<=', $to)
			->whereTo('>=', $from)
			->whereStatus('!=', Declaration::DRAFT)
			->sort(['from' => SORT_ASC])
			->getCollection();

	}

	/**
	 * La dernière déclaration déposée dont la période finit avant $date, avec ses cases : ce qu'elle a laissé à payer,
	 * à rembourser ou à reporter vaut pour la suite. Un brouillon n'engage à rien et ne compte pas.
	 *
	 * Sans index sur `to` ni `status` : une déclaration par période, douze par an au plus, et la lecture parcourt
	 * donc toujours peu de lignes.
	 */
	public static function getLastDeclaredBefore(string $date): Declaration {

		return Declaration::model()
			->select(['id', 'from', 'to', 'cerfa', 'cerfaYear', 'status', 'data'])
			->whereTo('<', $date)
			->whereStatus('!=', Declaration::DRAFT)
			->sort(['to' => SORT_DESC])
			->get();

	}

	/**
	 * La déclaration déposée d'une période, avec ses cases, ou une déclaration vide. Un brouillon n'engage à
	 * rien et ne compte pas.
	 */
	public static function getDeclaredByPeriod(string $from, string $to): Declaration {

		return Declaration::model()
			->select(['id', 'from', 'to', 'cerfa', 'cerfaYear', 'status', 'data'])
			->whereFrom($from)
			->whereTo($to)
			->whereStatus('!=', Declaration::DRAFT)
			->get();

	}

	/**
	 * Les brouillons de l'exercice, ceux que le changement de régime ou de fréquence emporte.
	 *
	 * Un brouillon ne porte que des valeurs recalculées à la prochaine visite : ses bornes cessent
	 * d'être celles d'une période, il ne survit donc pas au redécoupage.
	 *
	 * Une déclaration envoyée reste un brouillon jusqu'au compte rendu, et ne se supprime jamais, même
	 * rejetée : l'envoi se garde dix ans et la désigne (R-15, R-98).
	 *
	 * Une déclaration déposée puis rouverte ne se supprime pas non plus tant qu'elle porte les factures
	 * reçues qu'elle a déduites avant leur règlement (DeclarationPurchase) : la trace est seule à dire que
	 * la taxe a été déduite, et la perdre la ferait déduire de nouveau au règlement. Elle garde ses
	 * anciennes bornes, comme une déclaration envoyée.
	 */
	public static function getDraftsByFinancialYear(\financialYear\FinancialYear $eFinancialYear): \Collection {

		$mDeclaration = Declaration::model()
			->select(Declaration::getSelection())
			->whereFinancialYear($eFinancialYear)
			->whereStatus(Declaration::DRAFT)
			->where('NOT '.new DeclarationPurchaseModel()->whereDeclaration(new \Sql('m1.id'))->existsSql());

		return \company\TeletransmissionLib::whereNotSent($mDeclaration)->getCollection();

	}

	/**
	 * Formulaire applicable à un exercice, NULL tant qu'il n'a pas dit son régime de TVA.
	 *
	 * Le régime et la fréquence sont portés par l'exercice : le formulaire s'en déduit sans rien
	 * deviner. Le 3517-AGR (CA12A) est celui du régime simplifié agricole en déclaration annuelle ;
	 * ce même régime déposé au mois ou au trimestre sur option (CGI, art. 1693 bis) passe par la CA3,
	 * comme le réel normal. Le 3517-S (CA12) est celui du réel simplifié, annuel par définition.
	 *
	 * NULL n'est pas un échec : c'est un exercice dont la TVA n'a pas encore été paramétrée, et les
	 * écrans qui en dépendent le demandent avant d'afficher quoi que ce soit
	 * (FinancialYear::hasVatSettings()).
	 */
	public static function getCerfa(\financialYear\FinancialYear $eFinancialYear): ?string {

		if($eFinancialYear->empty() or $eFinancialYear->hasVatSettings() === FALSE) {
			return NULL;
		}

		return self::getCerfaBySystem($eFinancialYear['vatSystem'], $eFinancialYear['vatFrequency']);

	}

	/**
	 * Le formulaire d'un régime et d'une fréquence, pour qui les tient sans exercice, comme les hypothèses d'un
	 * prévisionnel.
	 */
	public static function getCerfaBySystem(string $vatSystem, string $vatFrequency): string {

		return match($vatSystem) {
			\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE => ($vatFrequency === \financialYear\FinancialYear::ANNUALLY) ? Declaration::CA12A : Declaration::CA3,
			\financialYear\FinancialYear::REEL_SIMPLIFIE => Declaration::CA12,
			\financialYear\FinancialYear::REEL_NORMAL => Declaration::CA3,
		};

	}

	/**
	 * @param Declaration $eDeclarationExisting Déclaration déjà enregistrée sur la période, s'il y en
	 *                    a une : elle garde son formulaire et son millésime. Réenregistrer ne doit
	 *                    pas changer le CERFA sous les pieds de l'utilisateur, qui vient de saisir
	 *                    sur celui que l'écran lui a servi.
	 * @param \financialYear\FinancialYear $eFinancialYearCerfa L'exercice qui gouverne la période et dit son formulaire
	 *                    (VatLib::getFinancialYearForCerfa()), quand ce n'est pas celui de rattachement.
	 * @param ?array $shown Ce que l'écran montrait de la comptabilité (readShown()), sans quoi une case qui compte les
	 *                    factures reçues ne change pas (hasUnseenFields())
	 */
	public static function saveCerfa(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, string $from, string $to, array $data, string $limit, bool $expertMode = FALSE, Declaration $eDeclarationExisting = new Declaration(), \financialYear\FinancialYear $eFinancialYearCerfa = new \financialYear\FinancialYear(), ?array $shown = NULL): void {

		if($eFinancialYearCerfa->empty()) {
			$eFinancialYearCerfa = $eFinancialYear;
		}

		// La période est unique : s'il existe déjà une déclaration, c'est elle qu'on met à jour.
		// Résolue ici quand l'appelant ne l'a pas passée, sans quoi un second enregistrement
		// violerait la contrainte d'unicité sur (from, to).
		if($eDeclarationExisting->empty()) {
			$eDeclarationExisting = self::getByDates($from, $to);
		}

		$search = VatLib::getSearchForPeriod($from, $to);

		$values = [
			'associates' => $eFinancialYear['associates'],
			'limit' => $limit, // Sauvegardé à titre historique
			'cerfa' => $eDeclarationExisting->hasData()
				? $eDeclarationExisting['cerfa']
				: self::getCerfa($eFinancialYearCerfa),
			// Millésime figé à l'enregistrement : la déclaration sera toujours relue avec le
			// formulaire en vigueur sur sa période, même après l'arrivée d'un nouveau millésime
			'cerfaYear' => $eDeclarationExisting->hasData()
				? $eDeclarationExisting->getCerfaYear()
				: CerfaLib::getYearForPeriod($from),
			'data' => $data,
			// Photo de la comptabilité au moment de l'enregistrement. C'est elle qui permettra de
			// dire plus tard ce qui a bougé dans le journal, indépendamment de ce que l'utilisateur
			// a pu corriger à la main : sans elle, une correction volontaire et une écriture passée
			// depuis sont indiscernables. Elle porte à part les factures reçues que les cases comptent,
			// seules que le dépôt trace (DeclarationPurchaseLib::attachDeclaration()) ; posées ici et non
			// dans les cases collectées, que l'écran et la comparaison des photos lisent case par case. Elle dit
			// aussi la règle de la base basculée qu'elle a suivie, à laquelle elle se compare (VatLib::getSearchForPhoto()).
			'collectedData' => self::getCollectedToday($eStructure, $eFinancialYear, $search, $eDeclarationExisting, $eFinancialYearCerfa),
			'expertMode' => $expertMode,
			// Réenregistrer rouvre la déclaration : ses montants ne sont plus ceux qui ont été
			// déposés, la mention « déclarée » ne veut donc plus rien dire
			'status' => Declaration::DRAFT,
			'declaredAt' => NULL,
			'declaredBy' => NULL,
			'financialYear' => $eFinancialYear,
			'updatedAt' => new \Sql('NOW()'),
			'updatedBy' => \user\ConnectionLib::getOnline(),
		];

		$collectedToday = $values['collectedData'];
		$cerfaClass = new Declaration(['cerfa' => $values['cerfa'], 'cerfaYear' => $values['cerfaYear'], 'from' => $from])->getCerfaClass();

		$mix = fn(Declaration $eDeclarationSaved): ?array => self::mixCollectedTaken(
			$values['cerfa'],
			$eDeclarationSaved,
			$data,
			self::mixCollected($cerfaClass, $eDeclarationSaved, $data, $collectedToday, $shown, isKeeping: FALSE),
			$collectedToday,
			$shown
		);

		// La photo de la comptabilité se prend avant la transaction, qui ne verrouille que le temps de l'écriture
		Declaration::model()->beginTransaction();

			if($eDeclarationExisting->exists()) {

				// La réouverture d'une déclaration déposée reste permise (R-100, R-101), pas celle d'une déclaration en route
				// vers les impôts
				$eDeclarationLocked = self::lock($eDeclarationExisting);

				if($eDeclarationLocked->empty() or $eDeclarationLocked->acceptUpdate() === FALSE) {
					self::refuseLocked($eDeclarationLocked);
					return;
				}

				if($shown === NULL and self::hasUnseenFields($eDeclarationLocked, $data, $collectedToday)) {
					self::refuseSave('accountingUnseen');
					return;
				}

				$values['collectedData'] = $mix($eDeclarationLocked);

				if($values['collectedData'] === NULL) {
					self::refuseSave('creditNoteSplit');
					return;
				}

				// Mise à jour en place, et non REPLACE : celui-ci supprimait la ligne pour la réinsérer,
				// ce qui changeait l'id à chaque enregistrement, réécrivait createdAt / createdBy avec
				// la date et l'utilisateur du dernier passage, et remettait à NULL les colonnes absentes
				// des valeurs insérées (accountedAt, paidAt...).
				//
				// parent::update() plutôt que self::update() : cette dernière journalise un changement
				// de statut, qui n'a pas lieu d'être ici.
				$eDeclaration = $eDeclarationExisting->merge($values);

				parent::update($eDeclaration, array_keys($values));

				// Réenregistrer une déclaration déposée la rouvre, ce que seule la comptabilité d'engagement permet
				// (Declaration::acceptUpdate()). Comme reopen() au livre des recettes, la réouverture entre dans
				// l'historique, seul à garder le dépôt qu'elle efface
				if($eDeclarationLocked->isDeclared()) {

					DeclarationHistoryLib::create(new DeclarationHistory([
						'declaration' => $eDeclaration,
						'action' => DeclarationHistory::REOPEN,
					]));

				}

			} else {

				if($shown === NULL and self::hasUnseenFields(new Declaration(), $data, $collectedToday)) {
					self::refuseSave('accountingUnseen');
					return;
				}

				// Sans montant enregistré, aucune case n'est gardée, et un avoir ne se compte pas en partie
				$values['collectedData'] = $mix(new Declaration());

				$eDeclaration = new Declaration(['from' => $from, 'to' => $to] + $values);

				self::create($eDeclaration);

			}

		Declaration::model()->commit();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_CERFA_SAVE, $eDeclaration);

	}

	/**
	 * Garde les montants enregistrés face à une comptabilité qui a changé depuis : la photo prend la comptabilité que
	 * l'écran montrait, et la déclaration ne s'en écarte plus (VatLib::getAccountingChanges()), sauf d'une écriture passée
	 * depuis l'affichage. Ni les cases ni le statut ne changent, une déclaration déposée le reste. Les factures reçues que
	 * les cases gardées ne comptent pas n'entrent pas dans la photo, le dépôt les tracerait comme déduites
	 * (mixCollectedTaken()).
	 *
	 * @param array $shown Ce que l'écran montrait de la comptabilité (readShown())
	 */
	public static function keepAmounts(\structure\Structure $eStructure, Declaration $e, array $shown): void {

		$collectedToday = self::getCollectedToday($eStructure, $e['financialYear'], VatLib::getSearchForPeriod($e['from'], $e['to']), $e, $e['financialYear']);

		Declaration::model()->beginTransaction();

			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->empty() or $eDeclarationLocked->acceptUpdate() === FALSE) {
				self::refuseLocked($eDeclarationLocked);
				return;
			}

			// Aucune case ne change : un avoir n'est pas compté en partie
			$e['collectedData'] = self::mixCollectedTaken(
				$eDeclarationLocked['cerfa'],
				$eDeclarationLocked,
				$eDeclarationLocked['data'],
				self::mixCollected($eDeclarationLocked->getCerfaClass(), $eDeclarationLocked, $eDeclarationLocked['data'], $collectedToday, $shown, isKeeping: TRUE),
				$collectedToday,
				$shown
			);
			$e['updatedAt'] = new \Sql('NOW()');
			$e['updatedBy'] = \user\ConnectionLib::getOnline();

			// parent::update() pour la raison de saveCerfa() : aucun changement de statut à journaliser
			parent::update($e, ['collectedData', 'updatedAt', 'updatedBy']);

		Declaration::model()->commit();

		\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_CERFA_SAVE, $e);

	}

	/** La photo de la comptabilité du jour : les cases, les factures reçues qu'elles comptent et la règle de la base basculée. */
	private static function getCollectedToday(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, \Search $search, Declaration $eDeclaration, \financialYear\FinancialYear $eFinancialYearCerfa): array {

		return VatLib::getCollectedData($eStructure, $eFinancialYear, $search, precision: 0, eDeclaration: $eDeclaration, eFinancialYearCerfa: $eFinancialYearCerfa)
			+ DeclarationPurchaseLib::getCollectedTaken($eStructure, $eFinancialYear, $search)
			+ [VatLib::FLIP_BASE_KEY => TRUE];

	}

	/**
	 * Ce que l'écran du formulaire montre de la comptabilité, que l'enregistrement et le geste qui garde les montants
	 * renvoient (readShown()) : la valeur de chaque case, celle qu'annonce l'avis des écarts quand il en parle, et les
	 * factures reçues que ces cases comptent.
	 *
	 * @param array $accountingChanges Les écarts de VatLib::getAccountingChanges()
	 * @param array $taken Les factures comptées (DeclarationPurchaseLib::getEntries())
	 * @return array{fields: array<string, float>, invoicings: list<int>}
	 */
	public static function getShown(array $collectedData, array $accountingChanges, array $taken): array {

		return [
			'fields' => array_replace($collectedData, array_map(fn(array $change) => $change['after'], $accountingChanges)),
			'invoicings' => array_column($taken, 'invoicing'),
		];

	}

	/**
	 * Ce que l'écran montrait (getShown()), relu du POST, NULL quand il manque ou ne se lit pas : une page ouverte avant que
	 * le formulaire ne l'envoie. Rien n'en est tenu pour vrai : une valeur affichée qui n'est pas celle du jour ne fait que
	 * laisser l'écart annoncé, et une facture affichée ne fait que rester dans la liste que le serveur a calculée.
	 *
	 * @return ?array{fields: array<string, float>, invoicings: list<int>}
	 */
	public static function readShown(?string $posted): ?array {

		$shown = ($posted === NULL) ? NULL : json_decode($posted, TRUE);

		if(
			is_array($shown) === FALSE or
			is_array($shown['fields'] ?? NULL) === FALSE or
			is_array($shown['invoicings'] ?? NULL) === FALSE
		) {
			return NULL;
		}

		return [
			'fields' => array_map(floatval(...), array_filter($shown['fields'], fn(mixed $value) => (is_int($value) or is_float($value)) and is_finite($value))),
			'invoicings' => array_values(array_filter($shown['invoicings'], is_int(...))),
		];

	}

	/**
	 * La photo que prend un enregistrement, ou le geste qui garde les montants (`$isKeeping`). Un écart n'est accepté que vu :
	 * prendre la comptabilité du jour partout ferait taire une écriture que personne n'a vue (VatLib::getAccountingChanges()),
	 * et partir la déclaration avec un montant périmé. Case par case :
	 *  - une case égale à la comptabilité du jour prend celle-ci ;
	 *  - une case réenregistrée à son montant garde la valeur de l'ancienne photo, sauf quand la structure garde ses montants ;
	 *  - une autre case prend la valeur que l'écran montrait (`$shown`), celle du jour quand rien n'a changé depuis ;
	 *  - sans cette valeur, elle garde celle de l'ancienne photo. Une première photo n'en a pas et prend celle du jour.
	 *
	 * La comparaison suit la règle du jour, que l'ancienne photo soit ou non d'avant FLIP_BASE_KEY, et la photo rendue porte
	 * la clé : un écart dû à la seule règle de la base, que l'écran taisait et que l'envoi refusait, s'affiche alors.
	 *
	 * Les cases « -credit-notes », que getChangedFields() ne compare pas, prennent celles du jour : aucun lecteur ne les lit
	 * dans la photo.
	 *
	 * @param class-string<CerfaLib> $class
	 * @param ?array $shown Ce que rend readShown()
	 */
	private static function mixCollected(string $class, Declaration $eDeclaration, array $data, array $collectedToday, ?array $shown, bool $isKeeping): array {

		$before = $eDeclaration->hasData() ? $eDeclaration['collectedData'] : NULL;

		// Une case absente vaut zéro à l'écran : celles qui ne sont servies qu'avec un montant, et le crédit reporté, que
		// VatLib::getCollectedData() retire quand la déclaration précédente n'est pas déposée et que l'avis lit à zéro
		$served = array_fill_keys($class::SERVED_FIELDS, 0.0);
		$absent = $served + [$class::PREVIOUS_CREDIT_FIELD => 0.0];

		if(array_key_exists($class::PREVIOUS_CREDIT_FIELD, $before ?? [])) {
			$collectedToday += [$class::PREVIOUS_CREDIT_FIELD => 0.0];
		}

		$collected = $collectedToday;

		foreach(array_keys($collectedToday + $served) as $field) {

			$field = (string)$field;

			if(
				in_array($field, [DeclarationPurchaseLib::COLLECTED_KEY, VatLib::FLIP_BASE_KEY], TRUE) or
				str_ends_with($field, '-credit-notes')
			) {
				continue;
			}

			$today = (float)($collectedToday[$field] ?? 0);

			if(self::isToday($data, $field, $today) or (array_key_exists($field, $data) === FALSE and $shown === NULL)) {
				continue;
			}

			if($isKeeping === FALSE and self::isKept($eDeclaration, $data, $field) and array_key_exists($field, ($before ?? []) + $served)) {
				$value = $before[$field] ?? 0.0;
			} else {
				$value = ($shown === NULL) ? NULL : ($shown['fields'][$field] ?? $absent[$field] ?? NULL);
				$value ??= $before[$field] ?? $today;
			}

			// La photo ne gagne pas une case que la comptabilité ne sert pas à zéro
			if(round((float)$value, 2) !== round($today, 2)) {
				$collected[$field] = (float)$value;
			}

		}

		return $collected;

	}

	/**
	 * La photo `$collected` avec les seules factures reçues que l'enregistrement compte (DeclarationPurchaseLib::mixTaken()),
	 * NULL quand il ne compte un avoir qu'en partie. Une case gardée ne compte pas les factures arrivées depuis, et cela
	 * vaut encore une fois l'écart accepté (keepAmounts()), quand la photo de la case est celle du jour.
	 *
	 * Une case saisie à un montant qui n'est pas la somme de ses factures compte quand même toutes celles que l'écran
	 * montrait : la structure corrige la case en voyant la facture comptée, et l'écran signale la case modifiée. Ne pas
	 * tracer la facture la ferait déduire une seconde fois par la déclaration suivante, en omission.
	 */
	private static function mixCollectedTaken(string $cerfa, Declaration $eDeclaration, array $data, array $collected, array $collectedToday, ?array $shown): ?array {

		if(array_key_exists(DeclarationPurchaseLib::COLLECTED_KEY, $collected) === FALSE) {
			return $collected;
		}

		$states = [];

		foreach(DeclarationPurchaseLib::COLLECTED_FIELDS as $field) {

			// Une case que rien n'envoie, ni l'écran ni la saisie, prend le montant du jour (mixCollected())
			$isServed = (array_key_exists($field, $data) === FALSE and $shown === NULL);

			$states[$field] = [
				'isToday' => ($isServed or self::isToday($data, $field, (float)($collectedToday[$field] ?? 0))),
				'isKept' => self::isKept($eDeclaration, $data, $field),
			];

		}

		$taken = DeclarationPurchaseLib::mixTaken(
			$cerfa,
			$eDeclaration->hasData() ? ($eDeclaration['collectedData'][DeclarationPurchaseLib::COLLECTED_KEY] ?? []) : [],
			$collectedToday[DeclarationPurchaseLib::COLLECTED_KEY],
			$states,
			$shown['invoicings'] ?? []
		);

		return ($taken === NULL) ? NULL : [DeclarationPurchaseLib::COLLECTED_KEY => $taken] + $collected;

	}

	/**
	 * Une case qui compte les factures reçues change par rapport à la déclaration enregistrée, ou à la comptabilité du jour
	 * au premier enregistrement. Sans ce que l'écran montrait, rien ne dit quelles factures ce montant compte : la photo ne
	 * les prendrait pas, et la déclaration suivante déduirait une seconde fois celles que la structure vient d'ajouter.
	 */
	private static function hasUnseenFields(Declaration $eDeclaration, array $data, array $collectedToday): bool {

		$reference = $eDeclaration->hasData() ? $eDeclaration['data'] : $collectedToday;

		return array_any(
			DeclarationPurchaseLib::COLLECTED_FIELDS,
			fn(string $field) => array_key_exists($field, $data) and round((float)$data[$field], 2) !== round((float)($reference[$field] ?? 0), 2)
		);

	}

	/** Nomme le refus d'un enregistrement et referme la transaction sur sa lecture, comme refuseLocked(). */
	private static function refuseSave(string $fail): void {

		Declaration::fail($fail);

		Declaration::model()->commit();

	}

	/** La case est enregistrée au montant de la comptabilité du jour. */
	private static function isToday(array $data, string $field, float $today): bool {
		return (array_key_exists($field, $data) and round((float)$data[$field], 2) === round($today, 2));
	}

	/**
	 * La case est réenregistrée au montant que la déclaration porte déjà. Une case que `$data` ne porte pas, un repère que le
	 * mode expert n'enregistre pas, n'a pas de montant à garder.
	 */
	private static function isKept(Declaration $eDeclaration, array $data, string $field): bool {

		return (
			$eDeclaration->hasData() and
			array_key_exists($field, $data) and
			round((float)$data[$field], 2) === round((float)($eDeclaration['data'][$field] ?? 0), 2)
		);

	}

	/**
	 * Dépose une déclaration : le rattachement des écritures que son calcul a prises, son statut, puis la
	 * validation de ces écritures dans chaque exercice ouvert qui en porte. Une année civile sur un exercice
	 * décalé en traverse deux, et une écriture rattrapée peut dater d'un exercice antérieur à la période.
	 *
	 * Rend TRUE quand le dépôt a validé au moins une pièce, pour que l'écran ne l'annonce qu'alors : FALSE sur un refus,
	 * au livre des recettes, et pour une déclaration qui ne prend aucune écriture encore à valider.
	 */
	public static function declare(Declaration $e): bool {

		$e->expects(['id', 'from', 'to']);

		Declaration::model()->beginTransaction();

			// Un envoi validé pendant ce temps déposerait la même déclaration une seconde fois
			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->acceptDeclare() === FALSE) {

				// Un double clic trouve la déclaration déjà déposée, un envoi en cours la trouve encore en brouillon
				if($eDeclarationLocked->empty()) {
					Declaration::fail('status.changed');
				} else if($eDeclarationLocked->isDeclared()) {
					Declaration::fail('status.alreadyDeclared');
				} else {
					Declaration::fail('status.transmissionPending');
				}

				// Rien n'est écrit : la transaction se referme sur sa lecture, un rollBack() vidant aussi celle de l'appelant
				Declaration::model()->commit();
				return FALSE;

			}

			self::lockFinancialYears();

			self::attachOperations($e);
			$validated = self::deposit($e, new \Sql('NOW()'), new \user\User());

		Declaration::model()->commit();

		return $validated;

	}

	/**
	 * La déclaration relue sous verrou dans la transaction qui l'écrit, pour réévaluer la garde que la page a lue sur
	 * l'instantané (R-91) : un envoi validé entre les deux figerait la déclaration sans que l'écriture le voie. La
	 * déclaration se verrouille avant ses envois, dans l'ordre de l'envoi d'une déclaration : deux ordres contraires
	 * s'interbloqueraient.
	 *
	 * Rend un élément vide quand la déclaration a été effacée depuis que la requête l'a lue : une réinitialisation (reset()),
	 * ou un exercice dont la TVA a changé de régime (FinancialYearLib::update()).
	 */
	private static function lock(Declaration $e): Declaration {

		$eDeclarationLocked = Declaration::model()
			->select(Declaration::getSelection())
			->whereId($e)
			->option('for-update')
			->get();

		if($eDeclarationLocked->empty()) {
			return $eDeclarationLocked;
		}

		// La sous-requête de la sélection lit l'instantané : les envois se relisent sous leur propre verrou
		$eDeclarationLocked['hasTransmissionPending'] = \company\TeletransmissionLib::isPending($e, TRUE);

		return $eDeclarationLocked;

	}

	/**
	 * Les exercices ouverts, verrouillés par identifiant croissant avant la première ligne d'écriture que le dépôt lit sous
	 * verrou ou écrit. La validation prend l'exercice avant les écritures qu'elle numérote (`journal\OperationLib::lockWhere()`),
	 * à la clôture comme au dépôt : un dépôt qui rattacherait et constaterait ses lignes avant de valider ses exercices
	 * prendrait les deux verrous dans l'ordre contraire, et s'interbloquerait avec une clôture. Ils se prennent après la
	 * déclaration et ses envois, l'envoi d'une déclaration ne verrouillant aucun exercice.
	 *
	 * Tous les exercices ouverts, et non ceux de la période : le calcul rattrape les écritures de tout exercice depuis la
	 * première déclaration déposée (`VatLib::getSearchForPeriod()`), et ceux que deposit() valide ne se connaissent qu'une
	 * fois le rattachement écrit.
	 *
	 * Un exercice qu'une clôture a validé pendant l'attente du verrou sort de la liste des exercices ouverts que lit la
	 * suite du dépôt (deposit(), la constatation et ses règlements) : le dépôt le traite comme un dépôt lancé après la
	 * clôture, sans écriture ni numéro dans l'exercice clos.
	 */
	private static function lockFinancialYears(): void {
		\financialYear\FinancialYearLib::lockOpenFinancialYears();
	}

	/**
	 * Le refus d'une écriture que la déclaration relue sous verrou n'accepte plus. Rien n'est écrit : la transaction se
	 * referme sur sa lecture, un rollBack() vidant aussi celle de l'appelant.
	 */
	private static function refuseLocked(Declaration $eDeclarationLocked): void {

		if($eDeclarationLocked->empty()) {
			Declaration::fail('status.changed');
		} else if($eDeclarationLocked['hasTransmissionPending']) {
			Declaration::fail('status.transmissionPending');
		} else {
			Declaration::fail('status.locked');
		}

		Declaration::model()->commit();

	}

	/**
	 * Dépose une déclaration envoyée et acceptée par les impôts, depuis la relève de ses comptes rendus et sans
	 * utilisateur connecté : la date est celle du dépôt qui fait foi, l'auteur celui qui a validé l'envoi (R-41). Ses
	 * écritures sont celles que l'envoi a rattachées, et la période ne se relit pas : une écriture saisie depuis l'envoi
	 * n'a pas été comptée par le message, et part dans la déclaration suivante (R-101).
	 */
	public static function declareTransmitted(Declaration $e, string $declaredAt, \user\User $eUser): void {

		$e->expects(['id', 'from', 'to']);

		Declaration::model()->beginTransaction();

			self::lockFinancialYears();

			self::deposit($e, $declaredAt, $eUser);

		Declaration::model()->commit();

	}

	/**
	 * Rouvre une déclaration déposée au livre des recettes pour qu'elle soit corrigée, puis déposée de nouveau en
	 * rectificative. Ses écritures restent rattachées, et un paiement déjà indiqué reste indiqué : la rectificative ne
	 * défait ni l'un ni l'autre.
	 */
	public static function reopen(Declaration $e): void {

		Declaration::model()->beginTransaction();

			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->acceptReopen() === FALSE) {
				self::refuseLocked($eDeclarationLocked);
				return;
			}

			$e['status'] = Declaration::DRAFT;
			$e['declaredAt'] = NULL;
			$e['declaredBy'] = NULL;
			self::update($e, ['status', 'declaredAt', 'declaredBy']);

			DeclarationHistoryLib::create(new DeclarationHistory([
				'declaration' => $e,
				'action' => DeclarationHistory::REOPEN,
			]));

		Declaration::model()->commit();

	}

	/**
	 * Indique une déclaration déposée comme passée en comptabilité, sans écriture de liquidation. Comme le dépôt, le
	 * passage se refuse sous verrou : deux envois simultanés poseraient deux fois sa date et son journal.
	 */
	public static function account(Declaration $e): void {

		Declaration::model()->beginTransaction();

			if(self::lockForAccount($e) === FALSE) {
				return;
			}

			$e['status'] = Declaration::ACCOUNTED;
			self::update($e, ['status']);

		Declaration::model()->commit();

	}

	/**
	 * Indique une déclaration comme payée. Comme la comptabilisation, le paiement se refuse sous verrou : deux envois
	 * simultanés poseraient deux fois sa date et son historique, et un paiement parti d'une page ouverte avant une
	 * réouverture ou un nouvel enregistrement remettrait à payé une déclaration redevenue brouillon.
	 */
	public static function pay(Declaration $e): void {

		Declaration::model()->beginTransaction();

			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->acceptPay() === FALSE) {

				Declaration::fail($eDeclarationLocked->isPaid() ? 'status.alreadyPaid' : 'status.changed');

				// Un rollBack() viderait aussi la transaction de l'appelant
				Declaration::model()->commit();
				return;

			}

			$e['status'] = Declaration::PAID;
			self::update($e, ['status']);

		Declaration::model()->commit();

	}

	/**
	 * Relit sous verrou, dans la transaction de l'appelant, la déclaration qui passe en comptabilité, pour réévaluer
	 * acceptAccount() sur la dernière version validée : deux envois simultanés lisent tous deux la déclaration à
	 * comptabiliser, et écriraient sinon deux fois les écritures de liquidation (`VatLib::createOperations()`). Sur un
	 * refus, la transaction se referme sans rien écrire.
	 */
	public static function lockForAccount(Declaration $e): bool {

		if(self::checkAccount(self::lock($e))) {
			return TRUE;
		}

		// Un rollBack() viderait aussi la transaction de l'appelant
		Declaration::model()->commit();

		return FALSE;

	}

	/**
	 * Le refus d'une déclaration qui ne passe pas en comptabilité, nommé pour l'onglet resté ouvert qui le lit.
	 */
	public static function checkAccount(Declaration $e): bool {

		if($e->acceptAccount()) {
			return TRUE;
		}

		if($e->empty()) {
			Declaration::fail('status.changed');
		} else if($e->isAccounted()) {
			Declaration::fail('status.alreadyAccounted');
		} else {
			Declaration::fail('status.locked');
		}

		return FALSE;

	}

	/**
	 * Rattache à la déclaration les écritures que son calcul prend, ce qui les fige (`journal\Operation::acceptWrite()`)
	 * sans les numéroter : un envoi les rattache dès qu'il part, et son rejet ne libère que celles qu'il a prises, que
	 * cette méthode rend (R-101).
	 */
	public static function attachOperations(Declaration $e): array {

		// Lu avant le changement de statut, qui ferait relire la période par ses seules écritures rattachées
		$search = VatLib::getSearchForPeriod($e['from'], $e['to']);

		// Les ventes déclarées par une rectificative entrent dans la déclaration sans y être comptées, ce qui les sort
		// des suivantes ; celles qui en attendent encore une restent écartées par les intervalles de rectification
		$search->set('vatRectified', 'all');

		// Les factures reçues que la déclaration déduit avant leur règlement se tracent au même moment, sous le même verrou
		DeclarationPurchaseLib::attachDeclaration($e);

		return \journal\OperationLib::attachToVatDeclaration($search, $e);

	}

	/**
	 * Rend TRUE quand la validation a numéroté au moins une pièce (OperationLib::lockByVatDeclaration()).
	 */
	private static function deposit(Declaration $e, \Sql|string $declaredAt, \user\User $eUser): bool {

		$e['status'] = Declaration::DECLARED;
		$e['declaredAt'] = $declaredAt;
		self::update($e, ['status', 'declaredAt'], $eUser);

		// Une déclaration rouverte après son paiement garde le paiement indiqué (reopen()) : la rectificative déposée,
		// elle redevient payée à la date de ce paiement, qu'aucun nouveau geste n'a à répéter
		$paidAt = Declaration::model()
			->select('paidAt')
			->whereId($e)
			->get()['paidAt'];

		if($paidAt !== NULL) {
			$e['status'] = Declaration::PAID;
			parent::update($e, ['status']);
		}

		// Rattachée à la déclaration avant sa validation, la constatation de la taxe déduite avant règlement est validée avec elle
		DeclarationPurchaseLib::writeEntry($e);

		$financialYearsAttached = \journal\OperationLib::getFinancialYearIdsByVatDeclaration($e);

		$validated = FALSE;

		foreach(\financialYear\FinancialYearLib::getOpenFinancialYears() as $eFinancialYear) {

			if(
				($eFinancialYear['startDate'] <= $e['to'] and $eFinancialYear['endDate'] >= $e['from']) or
				in_array($eFinancialYear['id'], $financialYearsAttached)
			) {

				if(\journal\OperationLib::lockByVatDeclaration($eFinancialYear, $e) > 0) {
					$validated = TRUE;
				}

			}

		}

		return $validated;

	}

	/**
	 * L'auteur de l'écriture est l'utilisateur connecté, sauf quand l'appelant écrit pour quelqu'un hors de toute
	 * connexion.
	 */
	public static function update(Declaration $e, array $properties, \user\User $eUser = new \user\User()): void {

		if($eUser->empty()) {
			$eUser = \user\ConnectionLib::getOnline();
		}

		$hasStatus = in_array('status', $properties);

		// Le dépôt et le paiement entrent dans l'historique, la réouverture y entre par reopen() et saveCerfa()
		$eDeclarationHistory = new DeclarationHistory();

		Declaration::model()->beginTransaction();

			if($hasStatus) {

				switch($e['status']) {

					// La date vient de deposit(), seul à poser ce statut : celle d'un envoi accepté est la date du dépôt
					// qui fait foi, antérieure à la lecture de son compte rendu
					case Declaration::DECLARED:
						$e['declaredBy'] = $eUser;
						$properties[] = 'declaredBy';
						$eDeclarationHistory = new DeclarationHistory([
							'declaration' => $e,
							'action' => DeclarationHistory::DECLARE,
							'doneAt' => $e['declaredAt'],
							'doneBy' => $eUser,
						]);
						break;

					case Declaration::ACCOUNTED:
						$e['accountedAt'] = new \Sql('NOW()');
						$e['accountedBy'] = $eUser;
						$properties[] = 'accountedAt';
						$properties[] = 'accountedBy';
						break;

					case Declaration::PAID:
						$e['paidAt'] = new \Sql('NOW()');
						$e['paidBy'] = $eUser;
						$properties[] = 'paidAt';
						$properties[] = 'paidBy';
						$eDeclarationHistory = new DeclarationHistory([
							'declaration' => $e,
							'action' => DeclarationHistory::PAY,
							'doneAt' => $e['paidAt'],
							'doneBy' => $eUser,
						]);
						break;

				}

			}

			$e['updatedAt'] = new \Sql('NOW()');
			$e['updatedBy'] = $eUser;
			$properties[] = 'updatedAt';
			$properties[] = 'updatedBy';

			parent::update($e, $properties);

			if($eDeclarationHistory->notEmpty()) {
				DeclarationHistoryLib::create($eDeclarationHistory);
			}

			// La phrase de cet événement annonce un nouveau statut : posée sur une écriture qui n'en
			// change pas, elle répète celui d'avant. La demande de remboursement, seul autre appelant,
			// porte son propre événement.
			if($hasStatus) {
				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_CERFA_STATUS, $e);
			}

		Declaration::model()->commit();

	}

	/**
	 * Les factures citées et l'historique partent avec la déclaration : sans clé étrangère, une ligne orpheline garderait son
	 * justificatif insupprimable (R-86).
	 */
	public static function delete(Declaration $e): void {

		Declaration::model()->beginTransaction();

			DeclarationProofLib::deleteByDeclaration($e);
			DeclarationPurchaseLib::deleteByDeclaration($e);
			DeclarationHistoryLib::deleteByDeclaration($e);

			parent::delete($e);

		Declaration::model()->commit();

	}

	/**
	 * Remet une déclaration aux valeurs calculées en l'effaçant. L'effacement se refuse sous verrou : un dépôt, une
	 * comptabilisation ou un envoi validé entre l'affichage de la page et l'effacement emporterait sinon une déclaration
	 * déposée. delete() reste sans garde ni journal : FinancialYearLib::update() l'appelle aussi en boucle sur les brouillons
	 * qu'un changement de régime de TVA a rendus caducs, et l'exercice raconte déjà ce geste.
	 */
	public static function reset(Declaration $e): void {

		Declaration::model()->beginTransaction();

			$eDeclarationLocked = self::lock($e);

			if($eDeclarationLocked->acceptReset() === FALSE) {
				self::refuseLocked($eDeclarationLocked);
				return;
			}

			self::delete($e);

			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_VAT_CERFA_RESET, $e);

		Declaration::model()->commit();

	}

	/**
	 * Une déclaration dont la période commence quand la structure n'est plus redevable ne peut plus générer ses
	 * écritures (`doCreateOperations`, accounting/vat/page/declaration.p.php) : `blocked` la marque quand elle
	 * n'est pas encore passée en comptabilité, sur un exercice qui en tient une. La base de la structure n'est
	 * pas ouverte par la page de paramétrage qui pèse le changement.
	 */
	public static function getFrom(\structure\Structure $eStructure, string $date, ?bool $hasVat): \Collection {

		\structure\StructureLib::connectDatabase($eStructure, FALSE);

		$cDeclaration = Declaration::model()
			->select([
				'id', 'from', 'to', 'accountedAt',
				'financialYear' => ['accountingMode']
			])
			->whereTo('>=', $date)
			->sort(['from' => SORT_ASC])
			->getCollection();

		foreach($cDeclaration as $eDeclaration) {

			$eDeclaration['blocked'] = (
				$hasVat === FALSE and
				$eDeclaration['from'] >= $date and
				$eDeclaration->isAccounted() === FALSE and
				$eDeclaration['financialYear']->isCashReceipts() === FALSE
			);

		}

		return $cDeclaration;

	}

}

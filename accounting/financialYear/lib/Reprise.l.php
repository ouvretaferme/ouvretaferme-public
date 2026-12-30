<?php
namespace financialYear;

/**
 * Reprise d'une comptabilité tenue par un cabinet, depuis la suite de ses FEC annuels : une méthode
 * par étape, appelée par le script `financialYear/configure/importFec`. Une étape refuse par
 * exception et rend son compte rendu par `$out`, pour servir aussi hors de la ligne de commande.
 *
 * L'écran d'import ne prend qu'un fichier à la fois et demande à l'utilisateur de trancher, pour
 * chaque exercice, le rattachement des journaux et des comptes que le cabinet nomme autrement que
 * le plan de OTF. Reprendre cinq exercices d'affilée par cet écran, c'est refaire cinq fois le même
 * arbitrage à la main. Ces étapes rejouent la chaîne du produit sans la contourner :
 * ImportLib::read(), create(), updateRuleValue(), validateRules(), treatImport(), en lisant le
 * rattachement dans un fichier JSON plutôt que dans un formulaire.
 *
 * Chaque étape reçoit ses paramètres sous les noms de la ligne de commande (`$arguments`), écrit
 * son journal ligne à ligne par `$out`, et n'écrit rien en base sans `$write`. Un refus lève une
 * exception qui le nomme, avant toute écriture.
 *
 * Le fichier de mapping (map=<chemin.json>) :
 *
 *   {
 *     "journaux":  {"<code FEC>": {"code": "<code OTF>", "name": "<libellé si création>"}},
 *     "paiements": {"<ModeRglt du FEC>": "<fqn d'une payment\\Method>"},
 *     "comptes":   {"<compte FEC>": "<classe du plan OTF>"}
 *   }
 *
 * `comptes` ne sert qu'aux cas que la résolution automatique ne couvre pas : ImportLib::findAccount()
 * s'arrête à trois caractères (ACCOUNT_MATCH_MIN_LENGTH), ce qui laisse sans réponse tout compte
 * dont le plan de OTF ne connaît que la racine à deux chiffres — 30, 34, 37, 58, 67, 70, 72. L'étape
 * d'import prolonge donc la même remontée d'un cran, en vérifiant chaque candidat par
 * AccountLabelLib::isFromClass(), le contrôle que treatImport() rejouera de son côté.
 */
class RepriseLib {

	const STEPS = ['enable', 'years', 'type', 'vat', 'journals', 'import', 'open', 'unopen', 'cancel', 'reopen', 'tiers', 'tiersBalance', 'bank', 'duplicate', 'replay', 'withdraw', 'delete', 'unvalidate', 'vatRules', 'status'];

	public static function run(string $step, \structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		if(in_array($step, self::STEPS, TRUE) === FALSE) {
			throw new \Exception('Étape inconnue : '.$step);
		}

		// Sans comptabilité, la base de la structure n'a aucune table comptable : seules l'activation
		// et l'empreinte de l'existant, prise avant elle, peuvent s'y jouer.
		if(in_array($step, ['enable', 'status'], TRUE) === FALSE and $eStructure->hasAccounting() === FALSE) {
			throw new \Exception('Comptabilité non activée sur la structure '.$eStructure['id'].' : step=enable d\'abord');
		}

		match($step) {
			'enable' => self::enable($eStructure, $arguments, $write, $out),
			'years' => self::years($eStructure, $arguments, $write, $out),
			'type' => self::type($eStructure, $arguments, $write, $out),
			'vat' => self::vat($eStructure, $arguments, $write, $out),
			'journals' => self::journals($eStructure, $arguments, $write, $out),
			'import' => self::import($eStructure, $arguments, $write, $out),
			'open' => self::open($eStructure, $arguments, $write, $out),
			'unopen' => self::unopen($eStructure, $arguments, $write, $out),
			'cancel' => self::cancel($eStructure, $arguments, $write, $out),
			'reopen' => self::reopen($eStructure, $arguments, $write, $out),
			'tiers' => self::tiers($eStructure, $arguments, $write, $out),
			'tiersBalance' => self::tiersBalance($eStructure, $arguments, $write, $out),
			'bank' => self::bank($eStructure, $arguments, $write, $out),
			'duplicate' => self::duplicate($eStructure, $arguments, $write, $out),
			'replay' => self::replay($eStructure, $arguments, $write, $out),
			'withdraw' => self::withdraw($eStructure, $arguments, $write, $out),
			'delete' => self::delete($eStructure, $arguments, $write, $out),
			'unvalidate' => self::unvalidate($eStructure, $arguments, $write, $out),
			'vatRules' => self::vatRules($eStructure, $arguments, $write, $out),
			'status' => self::status($eStructure, $arguments, $write, $out),
		};

	}

	/**
	 * Le retard d'une base qu'on ouvre sans la migrer, à dire avant de la connecter : la connexion lit
	 * déjà les exercices, et une colonne qu'un doNN non joué ajoute l'arrête sur une erreur SQL.
	 */
	public static function getLateWarning(\structure\Structure $eStructure): ?string {

		if($eStructure['version'] >= \data\MigrateLib::VERSION * 10) {
			return NULL;
		}

		return 'Base à la version '.$eStructure['version'].', sous '.(\data\MigrateLib::VERSION * 10).' : la lecture ne la migre pas, et une colonne qu\'elle n\'a pas encore l\'arrête sur une erreur SQL. La première étape lancée avec write=1 la migre.';

	}

	/**
	 * Connecte la base de la structure et pose ses exercices sur l'élément, du plus récent au plus
	 * ancien, comme l'écran les pose sur la structure connectée.
	 *
	 * Une lecture ou une simulation passe `migrate: FALSE` : elle ne change pas la base, schéma compris,
	 * et l'empreinte de l'existant se prend sur le schéma que la production porte. Une base en retard
	 * se dit, et la première étape qui écrit la migre en la connectant.
	 */
	public static function connect(\structure\Structure $eStructure, bool $migrate = TRUE): void {

		\structure\StructureLib::connectDatabase($eStructure, migrate: $migrate);

		if($eStructure->hasAccounting()) {
			$eStructure['eFinancialYear'] = FinancialYear::model()
				->select(FinancialYear::getSelection())
				->sort(['startDate' => SORT_DESC])
				->get();
		} else {
			$eStructure['eFinancialYear'] = new FinancialYear();
		}

		\structure\Structure::setConnected($eStructure);

	}

	/**
	 * La reprise s'écrit sans auteur, comme un import que la structure dépose à l'écran et que la
	 * file traite ensuite (ImportLib::treatByTask()) : personne n'y est en ligne, donc les
	 * écritures, les exercices et le journal des événements portent createdBy / doneBy à NULL et
	 * le canal cron. L'utilisateur ne l'a pas fait, et lui attribuer les écritures l'affichait
	 * comme leur auteur dans leur détail (décidé le 28/09/2026).
	 *
	 * Il ne signe que ce qui exige un auteur et que l'écran lui aurait fait signer : l'import du
	 * fichier (financialYearImport.createdBy, non nullable), et le plan comptable d'un exercice qui
	 * repart du générique (account.createdBy, non nullable, cf. years()). Les fiches
	 * d'immobilisation reçoivent le leur de asset\CabinetImportLib::getUser().
	 */
	public static function getUser(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): \user\User {

		if(($arguments['user'] ?? NULL) === NULL) {

			if($write) {
				throw new \Exception('Paramètre user=<id> requis pour écrire');
			}

			return new \user\User();

		}

		$eUser = \user\User::model()
			->select(['id', 'firstName', 'lastName'])
			->whereId((int)$arguments['user'])
			->get();

		if($eUser->empty()) {
			throw new \Exception('Utilisateur '.$arguments['user'].' introuvable.');
		}

		if(\structure\MemberLib::isMember($eUser, $eStructure) === FALSE) {
			throw new \Exception('L\'utilisateur '.$eUser['id'].' n\'est pas membre de la structure.');
		}

		$out('Import signé par #'.$eUser['id'].' '.$eUser['firstName'].' '.$eUser['lastName'].', écritures et journal sans auteur');

		return $eUser;

	}

	public static function getMap(array $arguments): array {

		$path = $arguments['map'] ?? NULL;

		if($path === NULL) {
			return ['journaux' => [], 'paiements' => [], 'comptes' => []];
		}

		if(is_readable($path) === FALSE) {
			throw new \Exception('Mapping illisible : '.$path);
		}

		$map = json_decode(file_get_contents($path), TRUE);

		if(is_array($map) === FALSE) {
			throw new \Exception('Mapping JSON invalide : '.$path.' ('.json_last_error_msg().')');
		}

		return $map + ['journaux' => [], 'paiements' => [], 'comptes' => []];

	}

	/**
	 * Le compte du plan de chaque banque restée sans numéro, quand les à-nouveaux le désignent sans
	 * aucun doute (décidé le 2026-11-11). Sans lui, aucune écriture ne se crée depuis les opérations
	 * de la banque (OperationLib::createBankOperationFromCashflow()), et seul le livre journal le dit.
	 *
	 * Les candidats sont les sous-comptes 512 des à-nouveaux de l'exercice ouvert qu'aucune autre
	 * banque ne porte. Une banque n'en prend un que de deux façons :
	 * - connectée, quand son solde moins ses opérations depuis l'ouverture égale au centime les
	 *   à-nouveaux d'un seul candidat ;
	 * - non connectée, quand elle est la seule banque sans numéro et le candidat le seul.
	 * Partout ailleurs elle reste à paramétrer par la structure, et le mail de reprise le lui demande.
	 * Une connectée dont le solde ne tombe sur rien n'est pas désignée même s'il n'y a qu'un
	 * candidat : le solde la contredit.
	 */
	private static function bank(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$eUser = self::getUser($eStructure, $arguments, $write, $out);

		if(\bank\BankAccountLib::acceptAccountNumber() === FALSE) {
			$out('Livre des recettes : aucune banque ne demande de numéro de compte.');
			return;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getLastOpen();

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ouvert.');
		}

		$cBankAccount = \bank\BankAccount::model()
			->select(['id', 'description', 'accountNumber', 'enableBankingBalance', 'enableBankingBalanceLastUpdate'])
			->whereStatus(\bank\BankAccount::ACTIVE)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		$incoherences = self::getBankIncoherences($eFinancialYear, $cBankAccount);

		foreach($incoherences as $incoherence) {
			$out('INCOHÉRENCE '.$incoherence);
		}

		$cBankAccountMissing = $cBankAccount->find(fn($eBankAccount) => $eBankAccount['accountNumber'] === NULL);

		if($cBankAccountMissing->empty()) {
			$out('Chaque banque porte son compte : rien à faire.');
			return;
		}

		$classesTaken = array_map(
			fn(string $accountNumber) => self::getBankClass($accountNumber),
			$cBankAccount->find(fn($eBankAccount) => $eBankAccount['accountNumber'] !== NULL)->getColumn('accountNumber')
		);

		$cOperation = \journal\Operation::model()
			->select([
				'accountLabel',
				'balance' => new \Sql('SUM(IF(type = "debit", amount, -amount))', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->whereAccountLabel('LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->group('accountLabel')
			->getCollection();

		$candidates = [];

		foreach($cOperation as $eOperation) {

			if(in_array(self::getBankClass($eOperation['accountLabel']), $classesTaken, TRUE) === FALSE) {
				$candidates[$eOperation['accountLabel']] = round($eOperation['balance'], 2);
			}

		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].', '.$cBankAccountMissing->count().' banque(s) sans numéro sur '.$cBankAccount->count());

		foreach($candidates as $label => $balance) {
			$out('  candidat '.$label.' à-nouveau '.self::money($balance));
		}

		$designations = [];

		foreach($cBankAccountMissing as $eBankAccount) {

			$prefix = '  banque #'.$eBankAccount['id'].' : ';

			if($eBankAccount['enableBankingBalance'] !== NULL and $eBankAccount['enableBankingBalanceLastUpdate'] !== NULL) {

				$balanceDate = substr($eBankAccount['enableBankingBalanceLastUpdate'], 0, 10);

				$eCashflow = \bank\Cashflow::model()
					->select(['movements' => new \Sql('SUM(amount)', 'float')])
					->whereAccount($eBankAccount)
					->whereStatus('!=', \bank\Cashflow::DELETED)
					->whereDate('>=', $eFinancialYear['startDate'])
					->whereDate('<=', $balanceDate)
					->get();

				$opening = round((float)$eBankAccount['enableBankingBalance'] - (float)$eCashflow['movements'], 2);
				$matches = array_keys(array_filter($candidates, fn(float $balance) => abs($balance - $opening) < 0.005));

				if(count($matches) === 1) {
					$designations[$eBankAccount['id']] = $matches[0];
					$out($prefix.$matches[0].', solde '.self::money((float)$eBankAccount['enableBankingBalance']).' au '.$balanceDate.' moins les opérations depuis l\'ouverture = '.self::money($opening));
				} else {
					$out($prefix.'à paramétrer par la structure, solde à l\'ouverture '.self::money($opening).' égal à '.count($matches).' candidat(s)');
				}

			} else if($cBankAccountMissing->count() === 1 and count($candidates) === 1) {
				$designations[$eBankAccount['id']] = array_key_first($candidates);
				$out($prefix.array_key_first($candidates).', seule banque sans numéro et seul candidat');
			} else {
				$out($prefix.'à paramétrer par la structure, non connectée, '.count($candidates).' candidat(s) pour '.$cBankAccountMissing->count().' banque(s)');
			}

		}

		// Deux banques sur le même sous-compte fusionneraient au grand livre : aucune des deux ne le prend.
		$counts = array_count_values($designations);
		$designations = array_filter($designations, fn(string $label) => $counts[$label] === 1);

		$out(count($designations).' banque(s) désignée(s), '.($cBankAccountMissing->count() - count($designations)).' à paramétrer par la structure : à écrire dans le mail de reprise');

		if($write === FALSE or $designations === []) {
			return;
		}

		\bank\BankAccount::model()->beginTransaction();

		foreach($designations as $bankAccountId => $label) {

			$eBankAccount = $cBankAccountMissing[$bankAccountId];
			$class = self::getBankClass($label);

			if(\account\AccountLib::askByClass($class, $eFinancialYear)->empty()) {

				$eAccountParent = \account\AccountLib::askByClass(\account\AccountSetting::BANK_ACCOUNT_CLASS, $eFinancialYear);

				$fw = new \FailWatch();

				$eAccount = new \account\Account();
				$eAccount->build(['financialYear', 'class', 'description'], [
					'financialYear' => $eFinancialYear['id'],
					'class' => $class,
					'description' => \bank\BankAccountUi::getAccountDescription($eBankAccount, $eAccountParent->notEmpty() ? $eAccountParent['description'] : NULL),
				]);

				$fw->validate();

				// account.createdBy n'est pas nullable : le compte créé porte l'utilisateur de la reprise.
				\user\ConnectionLib::setOnline($eUser);
				\account\AccountLib::create($eAccount);
				\user\ConnectionLib::setOnline(new \user\User());

				$out('  compte '.$class.' créé au plan');

			}

			$fw = new \FailWatch();

			$eBankAccount->build(['accountNumber'], ['accountNumber' => $class], new \PropertyList('update', 'reprise'));

			$fw->validate();

			\bank\BankAccountLib::update($eBankAccount, ['accountNumber']);

			$out('  banque #'.$bankAccountId.' rattachée au compte '.$class);

		}

		\bank\BankAccount::model()->commit();

	}

	/**
	 * Une banque qui porte déjà un numéro sans aucun à-nouveau sur ce compte, alors que les à-nouveaux
	 * de l'exercice ouvert portent une banque sur un sous-compte de 512 qu'aucune banque n'a. Le cabinet
	 * tenait la banque sur ce sous-compte, la banque de OTF écrit ses opérations sur le sien : la balance
	 * et le grand livre les séparent, et la banque perd son à-nouveau. Constat sur une reprise ISTEA :
	 * à-nouveau sur 51210000, banque connectée sur 512.
	 *
	 * Une banque sans numéro n'est pas jugée ici : step=bank la rattache ou la laisse à paramétrer.
	 * Un sous-compte orphelin sans banque numérotée privée d'à-nouveau n'est pas une incohérence : c'est
	 * un compte que la structure n'a pas connecté, ou celui d'une banque sans numéro.
	 *
	 * @return string[] une phrase par banque, vide si tout se tient
	 */
	public static function getBankIncoherences(FinancialYear $eFinancialYear, \Collection $cBankAccount): array {

		$cOperation = \journal\Operation::model()
			->select([
				'accountLabel',
				'balance' => new \Sql('SUM(IF(type = "debit", amount, -amount))', 'float'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(TRUE)
			->whereAccountLabel('LIKE', \account\AccountSetting::BANK_ACCOUNT_CLASS.'%')
			->group('accountLabel')
			->getCollection();

		$openings = [];

		foreach($cOperation as $eOperation) {
			$class = self::getBankClass($eOperation['accountLabel']);
			$openings[$class] = round(($openings[$class] ?? 0.0) + $eOperation['balance'], 2);
		}

		$classesTaken = [];

		foreach($cBankAccount as $eBankAccount) {
			if($eBankAccount['accountNumber'] !== NULL) {
				$classesTaken[] = self::getBankClass($eBankAccount['accountNumber']);
			}
		}

		$orphans = array_filter(
			$openings,
			fn(float $balance, string $class) => (in_array($class, $classesTaken, TRUE) === FALSE and abs($balance) >= 0.005),
			ARRAY_FILTER_USE_BOTH
		);

		if($orphans === []) {
			return [];
		}

		$incoherences = [];

		foreach($cBankAccount as $eBankAccount) {

			if($eBankAccount['accountNumber'] === NULL) {
				continue;
			}

			$class = self::getBankClass($eBankAccount['accountNumber']);

			if(array_key_exists($class, $openings)) {
				continue;
			}

			$incoherences[] = 'banque #'.$eBankAccount['id'].' sur '.$eBankAccount['accountNumber'].' sans à-nouveau, à-nouveaux de banque sur '.implode(', ', array_map(fn(string $class, float $balance) => $class.' ('.self::money($balance).')', array_keys($orphans), $orphans)).' : la banque et ses écritures de l\'exercice passent sur ce compte, ou l\'à-nouveau sur celui de la banque';

		}

		return $incoherences;

	}

	/**
	 * La classe du plan d'un compte de banque : son numéro sans les zéros de fin, comme
	 * bank\FecAttachLib compare la banque au FEC (le cabinet écrit 51200000 ce que la banque déclare 512).
	 */
	private static function getBankClass(string $accountNumber): string {
		return str_pad(rtrim($accountNumber, '0'), mb_strlen(\account\AccountSetting::BANK_ACCOUNT_CLASS), '0');
	}

	/**
	 * Les exercices, les imports et le registre : ce que step=status montre d'une structure dont la
	 * comptabilité est activée.
	 */
	private static function statusAccounting(\Closure $out): void {

		$cFinancialYear = \financialYear\FinancialYearLib::getAll();

		$out(str_repeat('=', 78));

		foreach($cFinancialYear as $eFinancialYear) {

			$cOperation = \journal\Operation::model()
				->select([
					'count' => new \Sql('COUNT(*)', 'int'),
					'debit' => new \Sql('SUM(IF(type = "debit", amount, 0))', 'float'),
					'credit' => new \Sql('SUM(IF(type = "credit", amount, 0))', 'float'),
				])
				->whereFinancialYear($eFinancialYear)
				->get();

			$out(
				substr($eFinancialYear['startDate'], 0, 4).
				'  #'.str_pad((string)$eFinancialYear['id'], 3).
				' '.str_pad($eFinancialYear['status'], 6).
				' '.str_pad($eFinancialYear['accountingType'], 8).
				' '.str_pad((string)$cOperation['count'], 6, ' ', STR_PAD_LEFT).' écriture(s)'.
				'  débit '.str_pad(self::money($cOperation['debit']), 12, ' ', STR_PAD_LEFT).
				'  crédit '.str_pad(self::money($cOperation['credit']), 12, ' ', STR_PAD_LEFT).
				'  écart '.self::money(round((float)$cOperation['debit'] - (float)$cOperation['credit'], 2))
			);

		}

		$cImport = \financialYear\ImportLib::getAll();

		$out(str_repeat('-', 78));

		foreach($cImport as $eImport) {
			$out('import #'.str_pad((string)$eImport['id'], 3).' '.str_pad($eImport['filename'], 26).' '.str_pad($eImport['status'], 18).' '.$eImport['startDate'].' → '.$eImport['endDate']);
		}

		$cAsset = \asset\Asset::model()
			->select(['count' => new \Sql('COUNT(*)', 'int'), 'value' => new \Sql('SUM(value)', 'float'), 'amortization' => new \Sql('SUM(economicAmortization)', 'float')])
			->get();

		$out(str_repeat('-', 78));
		$out('immobilisations : '.$cAsset['count'].' fiche(s), brut '.self::money($cAsset['value']).', cumul repris '.self::money($cAsset['amortization']));

	}

	private static function money(?float $value): string {
		return number_format((float)$value, 2, ',', ' ');
	}

	/**
	 * L'exercice d'un millésime, qui est l'année de sa clôture : celle que porte le nom du FEC
	 * (`<SIREN>FEC<AAAAMMJJ>`) et que le kit suit. Un premier exercice court (du 01/07 au 31/12/2024)
	 * ne couvre pas le 30 juin de son millésime, d'où la recherche par la clôture et non par une date
	 * du milieu de l'année.
	 *
	 * Un changement de date de clôture donne deux exercices clos la même année (du 01/04/2024 au
	 * 31/03/2025, puis du 01/04/2025 au 31/12/2025) : le millésime ne désigne alors rien, et l'étape
	 * refuse en nommant les deux plutôt que d'en prendre un. `endDate` les départage.
	 */
	public static function getByClosingYear(string $year, ?string $endDate = NULL): FinancialYear {

		if($endDate !== NULL) {

			if(substr($endDate, 0, 4) !== $year) {
				throw new \Exception('endDate='.$endDate.' ne clôt pas le millésime '.$year);
			}

			// Même refus qu'en l'absence d'endDate : deux exercices identiques ne se départagent pas,
			// et en prendre un sans rien dire importerait dans l'un ce que le contrôle lit dans l'autre.
			$cFinancialYear = FinancialYear::model()
				->select(FinancialYear::getSelection())
				->whereEndDate($endDate)
				->sort(['id' => SORT_ASC])
				->getCollection();

		} else {

			$cFinancialYear = FinancialYear::model()
				->select(FinancialYear::getSelection())
				->where('endDate BETWEEN '.FinancialYear::model()->format($year.'-01-01').' AND '.FinancialYear::model()->format($year.'-12-31'))
				->sort(['endDate' => SORT_ASC])
				->getCollection();

		}

		if($cFinancialYear->count() > 1) {

			$periods = [];

			foreach($cFinancialYear as $eFinancialYear) {
				$periods[] = '#'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'];
			}

			if($endDate !== NULL) {
				throw new \Exception('Deux exercices identiques se clôturent le '.$endDate.' ('.implode(', ', $periods).') : à corriger avant la reprise');
			}

			throw new \Exception('Deux exercices se clôturent en '.$year.' ('.implode(', ', $periods).') : préciser endDate=<AAAA-MM-JJ>');

		}

		return $cFinancialYear->empty() ? new FinancialYear() : $cFinancialYear->first();

	}

	/**
	 * La clôture que porte le nom d'un FEC conforme à l'article A. 47 A-1 du LPF, même motif que
	 * `preaccounting\FecCheckLib`. NULL pour un nom hors norme : l'étape retombe sur le millésime.
	 */
	public static function getClosingDateFromName(string $path): ?string {

		if(preg_match('/^\d{9}FEC(\d{4})(\d{2})(\d{2})/i', basename($path), $match) !== 1) {
			return NULL;
		}

		return checkdate((int)$match[2], (int)$match[3], (int)$match[1]) ? $match[1].'-'.$match[2].'-'.$match[3] : NULL;

	}

	/**
	 * L'exercice où importer un FEC. La date du nom n'est la clôture que pour un FEC d'exercice clos :
	 * celui d'un exercice en cours porte sa date d'extraction, que le contrôle du nom ne fait que
	 * signaler. Elle ne désigne donc l'exercice que si un exercice se clôt ce jour-là, et l'étape
	 * retombe sinon sur le millésime.
	 */
	public static function getForFec(string $year, string $path, ?string $endDate): FinancialYear {

		if($endDate !== NULL) {
			return self::getByClosingYear($year, $endDate);
		}

		$closing = self::getClosingDateFromName($path);

		if(
			$closing !== NULL and
			substr($closing, 0, 4) === $year and
			FinancialYear::model()->whereEndDate($closing)->exists()
		) {
			return self::getByClosingYear($year, $closing);
		}

		return self::getByClosingYear($year);

	}

	/**
	 * Active la comptabilité d'une structure qui ne l'a jamais ouverte, comme le bouton de l'écran de
	 * découverte : ses tables comptables, ses journaux de départ, son cahier Stripe s'il y a lieu.
	 * Aucun exercice n'est créé, c'est le rôle de step=years.
	 */
	public static function enable(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$out(str_repeat('=', 78));

		if($eStructure->hasAccounting()) {
			$out('Comptabilité déjà activée, rien à faire');
			return;
		}

		if($write === FALSE) {
			$out('Comptabilité à activer');
			return;
		}

		$fw = new \FailWatch();

		\company\CompanyLib::enableAccounting($eStructure);

		$fw->validate();

		$out('Comptabilité activée');

	}

	public static function years(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		$eUser = self::getUser($eStructure, $arguments, $write, $out);

		$years = array_filter(explode(',', (string)($arguments['years'] ?? '')));

		if($years === []) {
			throw new \Exception('Paramètre requis : years=2022,2023,…');
		}

		// Un premier exercice commence rarement un 1er janvier (chez une structure, FEC du 15/09/2024 au
		// 31/12/2025). startDate le fait commencer plus tôt, pour un seul millésime, et passe par
		// build() comme le reste : un début en cours de mois y est refusé (startDate.date).
		$startDate = $arguments['startDate'] ?? NULL;

		if($startDate !== NULL and count($years) > 1) {
			throw new \Exception('startDate ne vaut que pour un seul millésime : years=<AAAA>');
		}

		// Un exercice décalé finit hors du 31/12 (chez une structure, du 01/09/2022 au 31/08/2023). Le millésime
		// reste celui de l'année de fin, que les autres étapes retrouvent par getByClosingYear().
		$endDate = $arguments['endDate'] ?? NULL;

		if($endDate !== NULL and count($years) > 1) {
			throw new \Exception('endDate ne vaut que pour un seul millésime : years=<AAAA>');
		}

		$input = [
			'taxSystem' => $arguments['taxSystem'] ?? \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => $arguments['accountingType'] ?? \financialYear\FinancialYear::ACCRUAL,
			'plan' => $arguments['plan'] ?? \financialYear\FinancialYear::AGRICULTURAL,
			'legalCategory' => (int)($arguments['legalCategory'] ?? 1000),
			// gaecFormat.check ne l'exige que sous une catégorie juridique de GAEC, et l'ignore
			// partout ailleurs : le laisser nul est donc sans effet sur les autres formes, alors que
			// son absence refusait la création de tout exercice d'un GAEC.
			'gaecFormat' => $arguments['gaecFormat'] ?? NULL,
			'associates' => isset($arguments['associates']) ? (int)$arguments['associates'] : NULL,
		];

		$out(str_repeat('=', 78));

		foreach($years as $year) {

			$year = trim($year);

			$yearStart = $startDate ?? $year.'-01-01';
			$yearEnd = $endDate ?? $year.'-12-31';

			// La même période déjà là se saute ; une période qui en chevauche une autre se refuse,
			// sinon l'import du FEC tomberait dans un exercice aux mauvaises bornes et
			// isDateInFinancialYear() en écarterait les lignes hors période sans rien dire.
			$cFinancialYearOverlap = FinancialYear::model()
				->select(FinancialYear::getSelection())
				->where('startDate <= '.FinancialYear::model()->format($yearEnd).' AND endDate >= '.FinancialYear::model()->format($yearStart))
				->getCollection();

			if(
				$cFinancialYearOverlap->count() === 1 and
				$cFinancialYearOverlap->first()['startDate'] === $yearStart and
				$cFinancialYearOverlap->first()['endDate'] === $yearEnd
			) {
				$out($year.'  déjà présent (#'.$cFinancialYearOverlap->first()['id'].'), ignoré');
				continue;
			}

			if($cFinancialYearOverlap->notEmpty()) {

				$periods = [];

				foreach($cFinancialYearOverlap as $eFinancialYearOverlap) {
					$periods[] = '#'.$eFinancialYearOverlap['id'].' du '.$eFinancialYearOverlap['startDate'].' au '.$eFinancialYearOverlap['endDate'];
				}

				throw new \Exception('Le millésime '.$year.' du '.$yearStart.' au '.$yearEnd.' chevauche un exercice existant ('.implode(', ', $periods).')');

			}

			if($write === FALSE) {
				$out($year.'  à créer du '.$yearStart.' au '.$yearEnd.'  '.$input['taxSystem'].' / '.$input['accountingType'].' / '.$input['plan']);
				continue;
			}

			// Même chaîne qu'initializeFirst(). L'impôt n'est pas dans le FEC : l'exercice repris
			// reste sans valeur, et son prochain enregistrement au réel le demandera.
			$fw = new \FailWatch();

			$eFinancialYear = new \financialYear\FinancialYear();
			$eFinancialYear->build(array_values(array_diff(\financialYear\FinancialYearLib::getPropertiesCreate(), ['incomeTax'])), $input + [
				'startDate' => $yearStart,
				'endDate' => $yearEnd,
				'eStructure' => $eStructure,
			]);

			$fw->validate();

			// Le plan comptable d'un exercice se copie de celui d'un autre exercice, auteur compris,
			// sauf quand aucun n'a le même plan : AccountLib::duplicateForFinancialYear() repart
			// alors du générique, dont les comptes n'ont pas d'auteur, et account.createdBy n'est pas
			// nullable. L'utilisateur ne passe en ligne que pour ce cas, et le journal de la
			// création de cet exercice le porte donc aussi.
			$eFinancialYearReference = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

			if($eFinancialYearReference->empty()) {
				$eFinancialYearReference = \financialYear\FinancialYearLib::getAll()->first() ?? new \financialYear\FinancialYear();
			}

			$fromGeneric = ($eFinancialYearReference->empty() or $eFinancialYearReference['plan'] !== $eFinancialYear['plan']);

			if($fromGeneric) {
				\user\ConnectionLib::setOnline($eUser);
			}

			\financialYear\FinancialYearLib::create($eFinancialYear);

			if($fromGeneric) {
				\user\ConnectionLib::setOnline(new \user\User());
			}

			// Une date antérieure à la première ligne d'historique de hasVat se lit « non renseigné »,
			// donc sans TVA : un exercice repris qui commence avant elle porte la réponse de la
			// structure à son début, comme le premier exercice de l'onboarding. Une ligne tenant
			// jusqu'à la suivante, un exercice dont le début est déjà couvert n'écrit rien.
			\company\OnboardingLib::createHasVatHistoryForFirstFinancialYear($eStructure, $eFinancialYear);

			$out($year.'  créé #'.$eFinancialYear['id']);

		}

		return;

	}

	/**
	 * Le mode et le type de tenue ne se modifient que sur un exercice sans écriture
	 * (FinancialYearLib::getPropertiesUpdate()) : une écriture a été enregistrée sous un mode
	 * donné et rien ne la reprendrait. Basculer un exercice déjà importé suppose donc de le vider
	 * d'abord, ce que cette étape ne fait pas — elle échouerait, et c'est voulu.
	 */
	public static function type(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out(str_repeat('=', 78));
		$out('Exercice #'.$eFinancialYear['id'].' '.$year.' : '.$eFinancialYear['accountingMode'].' / '.$eFinancialYear['accountingType']);

		// Les trois propriétés voyagent ensemble : les étapes accountingType.reelNormal et
		// accountingType.cashReceipts ne se prononcent que si taxSystem et accountingMode ont été
		// construits, et laisseraient passer n'importe quelle valeur si on ne postait que le type.
		$input = [
			'taxSystem' => $arguments['taxSystem'] ?? $eFinancialYear['taxSystem'],
			'accountingMode' => $arguments['accountingMode'] ?? $eFinancialYear['accountingMode'],
			'accountingType' => $arguments['accountingType'] ?? $eFinancialYear['accountingType'],
		];

		// L'impôt ne se construit que s'il est donné : incomeTax.required refuse au réel le NULL que
		// portent la plupart des exercices, et taxSystem le précède pour que ses étapes le lisent.
		$propertiesType = ['taxSystem', 'accountingMode', 'accountingType'];

		if(isset($arguments['incomeTax'])) {
			$input['incomeTax'] = $arguments['incomeTax'];
			array_splice($propertiesType, 1, 0, ['incomeTax']);
		}

		// unlink=1 vide d'abord l'exercice des écritures nées d'un rattachement bancaire, par le geste
		// « Supprimer les écritures » d'une opération bancaire (OperationLib::unlinkCashflow()) :
		// l'opération repasse en attente, à rattacher de nouveau dans la nouvelle tenue. Une écriture
		// saisie sans opération bancaire n'a pas d'équivalent à reproduire : elle arrête tout, sauf avec
		// alone=1, qui la supprime quand la structure a choisi de refaire sa saisie dans la nouvelle tenue.
		if(($arguments['unlink'] ?? '0') === '1') {
			self::deleteOperations($eFinancialYear, (($arguments['alone'] ?? '0') === '1'), FALSE, $write, $out, $year);
		}

		if($write === FALSE) {
			$out('  à passer en '.$input['accountingMode'].' / '.$input['accountingType']);
			return;
		}

		$fw = new \FailWatch();

		// getPropertiesUpdate() comme update() lisent ce compteur sur l'élément — c'est la page du
		// produit qui le pose d'ordinaire, et update() le lit sans garde.
		$eFinancialYear['nOperation'] = \journal\OperationLib::countByFinancialYear($eFinancialYear);

		// update() journalise les changements en comparant l'élément à son état d'avant : la page
		// du produit et l'API posent toutes deux cette copie, elle n'est pas facultative.
		$eFinancialYear['eOld'] = clone $eFinancialYear;

		// getPropertiesUpdate() rend une closure et non une liste : c'est l'élément qui décide de
		// ce qui reste modifiable, mode et type de tenue n'y figurant que sur un exercice vide.
		$properties = \financialYear\FinancialYearLib::getPropertiesUpdate()($eFinancialYear);

		foreach(['accountingMode', 'accountingType'] as $property) {

			if(in_array($property, $properties, TRUE) === FALSE) {
				throw new \Exception($property.' n\'est pas modifiable sur cet exercice : le vider de ses écritures d\'abord.');
			}

		}

		// On ne construit que ces propriétés, dans cet ordre : build() pose à NULL toute
		// propriété listée qu'il ne trouve pas dans l'entrée, et legalCategory — modifiable, mais
		// hors sujet ici — ferait alors échouer son propre contrôle.
		$eFinancialYear->build($propertiesType, $input);

		$fw->validate();

		\financialYear\FinancialYearLib::update($eFinancialYear, $propertiesType);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

		$out('  devenu '.$eFinancialYear['taxSystem'].' / '.($eFinancialYear['incomeTax'] ?? 'impôt non renseigné').' / '.$eFinancialYear['accountingMode'].' / '.$eFinancialYear['accountingType']);

		return;

	}

	/**
	 * Le régime et la fréquence de TVA ne se posent plus sur un exercice clos (acceptUpdateVat()),
	 * et l'import clôt l'exercice qu'il reprend : ils se posent donc entre la création et l'import,
	 * par la chaîne de l'écran (financialYear/index.p.php, doUpdateVat). Le FEC ne les porte pas.
	 */
	public static function vat(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$years = array_filter(explode(',', (string)($arguments['years'] ?? '')));

		if($years === [] or isset($arguments['vatSystem'], $arguments['vatFrequency']) === FALSE) {
			throw new \Exception('Paramètres requis : years=2022,2023,… vatSystem=<régime> vatFrequency=<fréquence>');
		}

		$properties = ['vatSystem', 'vatFrequency', 'vatOptionFinancialYear', 'vatOptionDate'];

		$out(str_repeat('=', 78));

		foreach($years as $year) {

			$year = trim($year);

			$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

			if($eFinancialYear->empty()) {
				$out($year.'  aucun exercice (step=years le crée)');
				continue;
			}

			$eFinancialYear['eOld'] = clone $eFinancialYear;
			$eFinancialYear['nOperation'] = \journal\OperationLib::countByFinancialYear($eFinancialYear);

			// Un exercice que la structure a créé elle-même avant la date de son assujettissement ne porte aucune
			// réponse : hasVat=1 la pose sur ses dates, par l'écriture de la porte de l'assujettissement
			// (financialYear/hasVat.p.php), et jamais sur un exercice qui en porte déjà une.
			if(
				($arguments['hasVat'] ?? NULL) === '1' and
				\financialYear\FinancialYearLib::isHasVatMissing($eStructure, $eFinancialYear)
			) {

				if($write === FALSE) {
					$out($year.'  #'.$eFinancialYear['id'].'  redevable de la TVA à poser du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].', puis à passer en '.$arguments['vatSystem'].' / '.$arguments['vatFrequency']);
					continue;
				}

				// Copie : la ligne mémorisée de la structure garde sa réponse courante, seule la période la reçoit.
				$eConfiguration = clone $eStructure->conf();
				$eConfiguration['hasVatOld'] = $eConfiguration['hasVat'];
				$eConfiguration['hasVat'] = TRUE;

				\structure\ConfigurationLib::updateHasVatForPeriod($eConfiguration, $eFinancialYear['startDate'], $eFinancialYear['endDate']);

				$out($year.'  #'.$eFinancialYear['id'].'  redevable de la TVA du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate']);

			}

			\financialYear\FinancialYearLib::prepareForVatSettings($eStructure, $eFinancialYear);

			if($eFinancialYear['vatSystem'] === $arguments['vatSystem'] and $eFinancialYear['vatFrequency'] === $arguments['vatFrequency']) {
				$out($year.'  #'.$eFinancialYear['id'].'  déjà en '.$eFinancialYear['vatSystem'].' / '.$eFinancialYear['vatFrequency']);
				continue;
			}

			if($eFinancialYear->acceptUpdateVat() === FALSE) {
				throw new \Exception($year.' : la TVA de l\'exercice #'.$eFinancialYear['id'].' ne se modifie pas (non assujetti, clos ou déjà déclaré)');
			}

			$fw = new \FailWatch();

			$eFinancialYear->build($properties, $arguments);

			$fw->validate();

			if($write) {
				\financialYear\FinancialYearLib::update($eFinancialYear, $properties);
			}

			$out($year.'  #'.$eFinancialYear['id'].'  '.($write ? 'passé' : 'à passer').' en '.$eFinancialYear['vatSystem'].' / '.$eFinancialYear['vatFrequency']);

		}

		return;

	}

	public static function journals(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$map = self::getMap($arguments);

		$out(str_repeat('=', 78));

		// En simulation rien n'est créé, donc quatre codes du FEC envoyés vers un même journal
		// absent l'annonceraient quatre fois « à créer », alors que l'écriture n'en crée qu'un.
		$announced = [];

		foreach($map['journaux'] as $fecCode => $target) {

			$code = is_array($target) ? ($target['code'] ?? '') : (string)$target;
			$name = is_array($target) ? ($target['name'] ?? $code) : $code;
			$isReversable = is_array($target) ? (bool)($target['isReversable'] ?? FALSE) : FALSE;

			if(isset($announced[$code])) {
				$out(str_pad((string)$fecCode, 4).'→ '.$code.'  même journal, à créer ci-dessus');
				continue;
			}

			// Pas askByCode() : il lit le cache de deferred(), que create() n'invalide pas, et deux
			// codes du FEC envoyés vers un même journal à créer tombaient sur UNIQUE(code).
			$eJournalCode = \journal\JournalCode::model()
				->select(\journal\JournalCode::getSelection())
				->whereCode($code)
				->get();

			// Un exercice passé au livre des recettes masque tous les journaux sauf ACH, VEN et OD
			// (FinancialYearLib::update()), et le retour en comptabilité ne les réaffiche pas : un
			// journal qui reçoit la reprise resterait absent du livre-journal (4427, STK et ODB).
			if($eJournalCode->notEmpty() and $eJournalCode['isDisplayed'] === FALSE) {

				if($write) {

					$fw = new \FailWatch();

					$eJournalCode->build(['isDisplayed'], ['isDisplayed' => TRUE]);

					$fw->validate();

					\journal\JournalCodeLib::update($eJournalCode, ['isDisplayed']);

					\securing\LogLib::createByValues(\securing\LogSetting::EVENT_JOURNAL_CODE_UPDATE, ['journalCode' => $eJournalCode, 'properties' => ['isDisplayed']]);

				}

				$out(str_pad((string)$fecCode, 4).'→ '.$code.'  déjà présent (#'.$eJournalCode['id'].'), masqué, '.($write ? 'réaffiché' : 'à réafficher'));
				continue;

			}

			if($eJournalCode->notEmpty()) {
				$out(str_pad((string)$fecCode, 4).'→ '.$code.'  déjà présent (#'.$eJournalCode['id'].($eJournalCode['isReversable'] ? ', extournable' : '').')');
				continue;
			}

			if($write === FALSE) {
				$announced[$code] = TRUE;
				$out(str_pad((string)$fecCode, 4).'→ '.$code.'  à créer  « '.$name.' »'.($isReversable ? ', extournable' : ''));
				continue;
			}

			$fw = new \FailWatch();

			$eJournalCode = new \journal\JournalCode();
			// build() pose à FALSE un booléen absent de l'entrée, sans égard au défaut du schéma : le
			// journal naîtrait masqué, et ses écritures absentes des onglets du livre-journal.
			$eJournalCode->build(\journal\JournalCodeLib::getPropertiesCreate(), ['code' => $code, 'name' => $name, 'isReversable' => $isReversable, 'isDisplayed' => TRUE]);

			$fw->validate();

			\journal\JournalCodeLib::create($eJournalCode);

			$out(str_pad((string)$fecCode, 4).'→ '.$code.'  créé #'.$eJournalCode['id'].($isReversable ? ', extournable' : ''));

		}

		return;

	}

	/**
	 * Pourquoi un fichier est refusé devant l'ouverture en place (ImportLib::getOpeningGaps()), et ce qui reste possible.
	 */
	private static function printOpeningRefusal(array $gaps, \Closure $out): void {

		if($gaps['refusal'] === 'repeated') {
			$out('  ces écritures dépassent le solde du compte 12, le résultat à affecter, à leur date, et on y retrouve un montant déjà affecté :');
			self::printOpeningEntries($gaps['repeated'], $out);
			$out('  demander un FEC '.($gaps['keptBy'] === NULL ? 'avec ses à-nouveaux, ou ' : '').'sans cette affectation du résultat.');
			$out('  si la première affectation a été annulée, déposer d\'abord le fichier qui contient cette annulation.');

			if($gaps['isShareRepeated']) {
				$out('  si c\'est la part d\'un autre associé, demander un FEC qui contient les deux parts, et retirer la première de l\'exercice avant de le déposer.');
			}

			self::printOpeningOwner($gaps['owner'], 'il doit aussi être absent du nouveau FEC', $out);
			return;
		}

		if($gaps['refusal'] === 'closing') {
			$out('  les à-nouveaux du fichier s\'écartent de la clôture de l\'exercice précédent :');
			self::printOpeningGaps($gaps['closing'], $out);
			$out('  demander un FEC dont les à-nouveaux sont ceux de cette clôture, ou sans à-nouveaux ni les virements et extournes de l\'ouverture.');
			return;
		}

		if($gaps['refusal'] === 'remaining') {
			$out('  l\'exercice a des à-nouveaux que OTF n\'a pas calculés, et qu\'un remplacement laisserait :');
			self::printOpeningEntries($gaps['remaining'], $out);
			$out('  '.match($gaps['keptBy']) {
				'validated' => 'une partie est validée : demander un FEC sans à-nouveaux ni les virements et extournes de l\'ouverture.',
				'imported' => 'ils viennent d\'un FEC : retirer d\'abord cet import.',
				'written' => 'ils ont été saisis : supprimer d\'abord ces écritures.',
			});
			return;
		}

		$out('  les à-nouveaux du fichier s\'écartent de l\'ouverture en place, que OTF ne peut pas retirer :');
		self::printOpeningGaps($gaps['kept'], $out);
		$out('  '.match($gaps['keptBy']) {
			'validated' => 'ses écritures sont validées : demander un FEC sans à-nouveaux ni les virements et extournes de l\'ouverture.',
			'imported' => 'elle vient d\'un FEC : retirer d\'abord cet import.',
			'written' => 'elle a été saisie : supprimer d\'abord ces écritures.',
			'file' => 'un autre fichier en attente la remplace : ses à-nouveaux et ceux-ci doivent être les mêmes.',
		});

	}

	private static function printOpeningOwner(array $lines, string $action, \Closure $out): void {

		if($lines === []) {
			return;
		}

		$out('  virements du 108 où se retrouve le montant que OTF a déjà viré :');
		self::printOpeningEntries($lines, $out);
		$out('  normal si le virement est nouveau ou si des mouvements restent à importer ou à saisir. Si c\'est le même virement, '.$action.'.');

	}

	private static function printOpeningGaps(array $gaps, \Closure $out): void {

		foreach($gaps as $account => $gap) {
			$out('    '.$account.' : '.self::money($gap['opening']).' en place, '.self::money($gap['file']).' dans le fichier, écart '.self::money($gap['gap']));
		}

	}

	private static function printOpeningEntries(array $lines, \Closure $out): void {

		foreach($lines as $line) {
			$out('    '.(isset($line['date']) ? $line['date'].' ' : '').($line['number'] === '' ? '' : 'écriture '.$line['number'].' : ').$line['account'].' '.self::money($line['amount']).(isset($line['balance']) ? ', solde '.self::money($line['balance']) : ''));
		}

	}

	public static function import(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {



		$path = $arguments['fec'] ?? NULL;
		$year = (string)($arguments['year'] ?? '');
		$financialYearStatus = ($arguments['status'] ?? 'closed') === 'open'
			? \financialYear\Import::OPEN
			: \financialYear\Import::CLOSED;

		if($path === NULL or $year === '') {
			throw new \Exception('Paramètres requis : fec, year');
		}

		if(is_readable($path) === FALSE) {
			throw new \Exception('FEC illisible : '.$path);
		}

		$eUser = self::getUser($eStructure, $arguments, $write, $out);
		$map = self::getMap($arguments);

		$eFinancialYear = self::getForFec($year, $path, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {

			if($write === FALSE) {
				$out('Aucun exercice ne couvre '.$year.' pour l\'instant (step=years le crée).');
				return;
			}

			throw new \Exception('Aucun exercice ne couvre '.$year.' : lancer step=years d\'abord.');

		}

		// L'exercice de référence de la structure connectée commande le plan comptable que
		// treatImport() consultera. Sans ce recalage, un import sur 2022 résoudrait ses comptes
		// dans le plan de 2026.
		$eStructure['eFinancialYear'] = $eFinancialYear;
		\structure\Structure::setConnected($eStructure);

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate']);
		$out(str_repeat('=', 78));

		if($write === FALSE) {
			$out('DRY-RUN : l\'import ne peut pas être simulé, ImportLib::create() écrit avant de');
			$out('rendre la main. Relancer avec write=1.');
			return;
		}

		// ImportLib::read() est la lecture de l'écran d'import : le fichier passe par les mêmes
		// contrôles (format, fichier de OTF, exercice, doublon, dates hors de l'exercice, total ou
		// à-nouveaux déséquilibrés) et l'import en sort avec ses règles extraites, prêt à être enregistré.
		$eImport = new \financialYear\Import([
			'createdBy' => $eUser,
		]);

		$problems = \financialYear\ImportLib::read($eStructure, $eImport, basename($path), file_get_contents($path));

		if($problems !== []) {

			foreach($problems as $code => $problem) {

				$out('  refusé : '.$code.' ('.$problem['count'].')');

				if($code === 'content.opening') {
					self::printOpeningRefusal($problem['items'][0][1], $out);
				}

			}

			return;

		}

		if($eImport['financialYear']->empty() or $eImport['financialYear']->is($eFinancialYear) === FALSE) {
			$out('  refusé : le fichier ne commence pas sur l\'exercice #'.$eFinancialYear['id']);
			return;
		}

		$fw = new \FailWatch();

		$eImport->build(['financialYearStatus'], ['financialYearStatus' => $financialYearStatus]);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('La balance du fichier n\'est pas équilibrée, l\'exercice ne peut pas être clôturé (status=open pour l\'ouvrir).'));

		// Un exercice qui porte déjà des à-nouveaux les recevrait une seconde fois : treatImport()
		// n'écarte ou ne remplace ceux du fichier que si openingAction le dit. Le choix se pose
		// par la même règle que l'écran (ImportLib::isOpeningReplaceable(), que getLotContext()
		// lit pour hasOpeningQuestion) : seule une ouverture calculée par OTF et encore
		// supprimable se remplace, et read() a refusé un fichier dont aucun choix ne tient
		// (ImportLib::getOpeningGaps()). Ailleurs,
		// deleteOpening() n'aurait rien à retirer et « remplacer » ajouterait les à-nouveaux du
		// fichier à ceux en place : l'écran écarte alors ceux du fichier sans demander, la reprise
		// aussi.
		if($eImport['warningOpening'] === TRUE) {

			$opening = $arguments['opening'] ?? NULL;

			if(\financialYear\ImportLib::isOpeningReplaceable($eFinancialYear)) {

				if($opening === NULL) {
					throw new \Exception('L\'exercice #'.$eFinancialYear['id'].' porte une ouverture calculée par OTF : préciser opening=skip (garder ses à-nouveaux) ou opening=replace (prendre ceux du fichier).');
				}

				$fw = new \FailWatch();

				$eImport->build(['openingAction'], ['openingAction' => $opening]);

				$fw->validate(onKo: function(\FailWatch $fw) use($eImport, $opening, $out) {

					if($fw->has('Import::openingAction.gap') === FALSE) {
						throw new \Exception('opening= attend skip ou replace.');
					}

					$isSkip = ($opening === \financialYear\Import::SKIP);

					if($isSkip === FALSE and $eImport['openingGaps']['remaining'] !== []) {
						self::printOpeningEntries($eImport['openingGaps']['remaining'], $out);
						throw new \Exception('L\'exercice garderait ces à-nouveaux, que OTF n\'a pas calculés, avec ceux du fichier : seul opening=skip est possible.');
					}

					self::printOpeningGaps($eImport['openingGaps'][$isSkip ? 'kept' : 'closing'], $out);

					throw new \Exception($isSkip ?
						'opening=skip laisserait ces écarts entre l\'ouverture en place et les à-nouveaux du fichier : seul opening=replace est possible.' :
						'Les à-nouveaux du fichier s\'écartent de la clôture de l\'exercice précédent hors des capitaux propres : seul opening=skip est possible.');

				});

			} else {

				if($opening === \financialYear\Import::REPLACE) {
					throw new \Exception('L\'exercice #'.$eFinancialYear['id'].' porte des à-nouveaux que OTF ne peut pas retirer (ouverture saisie à la main, exercice clos ou ligne numérotée) : seul opening=skip est possible.');
				}

				$eImport['openingAction'] = \financialYear\Import::SKIP;

			}

			$out('  à-nouveaux du fichier : '.($eImport['openingAction'] === \financialYear\Import::SKIP ? 'écartés, ceux de OTF restent' : 'remplacent ceux de OTF'));

			if($eImport['openingAction'] === \financialYear\Import::REPLACE and $eImport['openingGaps']['closing'] !== []) {
				$out('  écarts avec la clôture de l\'exercice précédent, dans les capitaux propres :');
				self::printOpeningGaps($eImport['openingGaps']['closing'], $out);
			}

		}

		if($eImport['openingGaps'] !== NULL) {
			self::printOpeningOwner($eImport['openingGaps']['owner'], 'retirer l\'import', $out);
		}

		if($eImport['openingGaps'] !== NULL and $eImport['openingGaps']['moved'] !== []) {
			$out('  virements qui dépassent le solde du compte à leur date : à vérifier');
			self::printOpeningEntries($eImport['openingGaps']['moved'], $out);
		}

		if($eImport['openingGaps'] !== NULL and $eImport['openingGaps']['shared'] !== []) {
			$out('  affectations du résultat du montant et du compte d\'une affectation déjà passée : à vérifier');
			self::printOpeningEntries($eImport['openingGaps']['shared'], $out);
		}

		if($eImport['openingGaps'] !== NULL and $eImport['openingGaps']['reversed'] !== []) {
			$out('  écritures du premier jour identiques à une extourne de l\'ouverture : à vérifier');
			self::printOpeningEntries($eImport['openingGaps']['reversed'], $out);
		}

		if(\financialYear\ImportLib::deposit($eStructure, $eImport) !== []) {
			throw new \Exception('Ce fichier vient d\'être déposé par un autre envoi : rien n\'est créé.');
		}

		$out('Import #'.$eImport['id'].' créé · '.$eImport['filename'].' · '.$eImport['startDate'].' → '.$eImport['endDate']);

		// L'avertissement se lève dès la création et treatImport() ressort aussitôt tant qu'il
		// n'est pas tranché : le confirmer après le premier passage laisserait `rules` vide, faute
		// d'avoir jamais été extraites. Celui des à-nouveaux est déjà tranché par openingAction.
		// L'écart de reprise d'amortissement est attendu tant que le registre des immobilisations
		// n'est pas saisi : il ne se lève qu'au dernier exercice, celui sur lequel les fiches sont
		// reprises. Le confirmer ici ne masque rien, le contrôle final le rejoue.
		if($eImport['warningResume'] === TRUE and $eImport['warningResumeAction'] === NULL) {
			\financialYear\ImportLib::confirmWarningResume($eImport, TRUE);
			$out('  écart de reprise d\'amortissement : confirmé');
		}

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		self::createSubAccounts($eStructure, $eImport, $eFinancialYear, $eUser, $out);

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		// read() a extrait les règles : validateRules() rend l'import à la file quand toutes ont
		// une réponse, et le laisse sinon en attente du mapping, qui répond là où l'écran
		// interroge l'utilisateur.
		\financialYear\ImportLib::validateRules($eImport);

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		\financialYear\ImportLib::treatImport($eStructure, $eImport);

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		if($eImport['status'] === \financialYear\Import::DONE) {
			$out('Import terminé sans arbitrage.');
			return;
		}

		// --- rattachement des journaux

		$cJournalCode = \journal\JournalCodeLib::deferred();

		foreach($eImport['rules']['journaux'] as $fecCode => $rule) {

			if(count($rule['journalCode']) > 0) {
				continue;
			}

			$target = $map['journaux'][$fecCode] ?? NULL;
			$code = is_array($target) ? ($target['code'] ?? NULL) : $target;

			if($code === NULL) {
				$out('  journal '.$fecCode.' « '.$rule['label'].' » sans correspondance dans le mapping');
				continue;
			}

			$eJournalCode = \journal\JournalCodeLib::askByCode($code);

			if($eJournalCode->empty()) {
				$out('  journal '.$fecCode.' → '.$code.' : ce code n\'existe pas dans la structure');
				continue;
			}

			\financialYear\ImportLib::updateRuleValue($eImport, [
				'type' => 'journaux',
				'key' => $fecCode,
				'value' => $eJournalCode['id'],
			]);

			$out('  journal '.str_pad((string)$fecCode, 4).'« '.str_pad(mb_substr($rule['label'], 0, 24), 24).' » → '.$code);

		}

		// --- rattachement des comptes

		$cAccount = \account\AccountLib::deferred($eStructure, $eFinancialYear);

		$resolve = function(string $account) use ($cAccount, $map): ?string {

			if(isset($map['comptes'][$account])) {
				return $map['comptes'][$account];
			}

			// Même remontée que findAccount(), poursuivie jusqu'à deux caractères. Le candidat
			// n'est retenu que s'il passe isFromClass(), que treatImport() rejouera : un compte
			// choisi hors de sa branche ferait lever une exception au moment d'écrire.
			for($length = mb_strlen($account); $length >= 2; $length--) {

				$class = mb_substr($account, 0, $length);
				$eAccount = $cAccount->find(fn($e) => $e['class'] === $class, limit: 1, default: new \account\Account());

				if($eAccount->notEmpty() and \account\AccountLabelLib::isFromClass($account, $eAccount['class'])) {
					return $eAccount['class'];
				}

			}

			return NULL;

		};

		foreach($eImport['rules']['comptes'] as $fecAccount => $rule) {

			if($rule['account'] !== NULL) {
				continue;
			}

			$class = $resolve((string)$fecAccount);

			if($class === NULL) {
				$out('  compte '.$fecAccount.' « '.$rule['label'].' » sans correspondance');
				continue;
			}

			\financialYear\ImportLib::updateRuleValue($eImport, [
				'type' => 'comptes',
				'key' => $fecAccount,
				'value' => $class,
			]);

			$out('  compte  '.$fecAccount.' « '.str_pad(mb_substr($rule['label'], 0, 24), 24).' » → '.$class);

		}

		// --- rattachement des modes de règlement

		$cMethod = \payment\MethodLib::getByStructure($eStructure, FALSE);

		foreach($eImport['rules']['paiements'] as $fecMode => $rule) {

			if(count($rule['payment']) > 0) {
				continue;
			}

			$fqn = $map['paiements'][$fecMode] ?? NULL;

			if($fqn === NULL) {
				$out('  règlement '.$fecMode.' sans correspondance dans le mapping');
				continue;
			}

			$eMethod = $cMethod->find(fn($e) => $e['fqn'] === $fqn, limit: 1, default: new \payment\Method());

			if($eMethod->empty()) {
				$out('  règlement '.$fecMode.' → '.$fqn.' : mode de paiement introuvable');
				continue;
			}

			\financialYear\ImportLib::updateRuleValue($eImport, [
				'type' => 'paiements',
				'key' => $fecMode,
				'value' => $eMethod['id'],
			]);

			$out('  règlement '.str_pad((string)$fecMode, 10).' → '.$fqn);

		}

		// --- traitement

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		\financialYear\ImportLib::validateRules($eImport);

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		\financialYear\ImportLib::treatImport($eStructure, $eImport);

		$eImport = \financialYear\ImportLib::getById($eImport['id']);

		$out(str_repeat('-', 78));
		$out('Statut : '.$eImport['status']);

		if($eImport['status'] !== \financialYear\Import::DONE) {

			foreach(['journaux', 'comptes', 'paiements'] as $type) {

				foreach($eImport['rules'][$type] as $key => $rule) {

					$missing = match($type) {
						'journaux' => count($rule['journalCode']) === 0,
						'paiements' => count($rule['payment']) === 0,
						default => $rule['account'] === NULL,
					};

					if($missing) {
						$out('  reste à trancher : '.$type.' '.$key.' « '.$rule['label'].' »');
					}

				}

			}

		}

		return;

	}

	/**
	 * Les comptes du cabinet qui entrent au plan (ImportLib::createSubAccounts()), dits dans le compte rendu.
	 * treatImport() les fait entrer de toute façon : l'appel d'ici, juste après read(), sert à les nommer.
	 */
	private static function createSubAccounts(\structure\Structure $eStructure, \financialYear\Import $eImport, \financialYear\FinancialYear $eFinancialYear, \user\User $eUser, \Closure $out): void {

		$moved = \financialYear\ImportLib::createSubAccounts($eStructure, $eImport, $eFinancialYear, $eUser);

		foreach($moved as $fecAccount => [$parent, $class]) {
			$out('  sous-compte '.$fecAccount.' → '.$class.' (au lieu de '.$parent.')');
		}

		$out('  '.count($moved).' compte(s) du cabinet sur leur propre compte');

	}

	/**
	 * L'exercice qui suit le dernier FEC repris n'a rien reçu du cabinet : ses à-nouveaux, le
	 * résultat à affecter et les extournes viennent de l'ouverture du produit, la même que celle
	 * de l'écran (FinancialYearLib::openFinancialYear()). Elle exige l'exercice précédent clos :
	 * c'est ce que status=closed à l'import pose, sans rejouer une clôture dont les écritures
	 * (dotations, rattachements, stocks) sont déjà dans le FEC.
	 */
	public static function open(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		$eUser = self::getUser($eStructure, $arguments, $write, $out);

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		$eStructure['eFinancialYear'] = $eFinancialYear;
		\structure\Structure::setConnected($eStructure);

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate']);
		$out(str_repeat('=', 78));

		// À blanc, l'exercice précédent n'existe souvent pas encore : la simulation le dit sans
		// interrompre l'enchaînement, l'écriture l'exige.
		if($eFinancialYearPrevious->empty()) {

			if($write === FALSE) {
				$out('  aucun exercice ne précède '.$year.' pour l\'instant : l\'ouverture se simule après l\'import.');
				return;
			}

			throw new \Exception('Aucun exercice ne précède '.$year.' : rien à reporter.');

		}

		// Avant acceptOpen(), qui admet l'ouverture qui suit un livre au passage au réel : celle-là attend le solde
		// des comptes bancaires et la durée restante des biens, que seul l'écran recueille.
		if($eFinancialYearPrevious->isCashReceipts()) {
			throw new \Exception('L\'exercice précédent (#'.$eFinancialYearPrevious['id'].') est au livre des recettes : il n\'a pas de bilan à reporter, '.$year.' s\'ouvre par un bilan d\'ouverture.');
		}

		if($eFinancialYear->acceptOpen() === FALSE) {

			if($eFinancialYear->hasOpeningBalance()) {
				throw new \Exception('L\'exercice '.$year.' porte déjà un bilan d\'ouverture.');
			} else {
				throw new \Exception('L\'exercice précédent (#'.$eFinancialYearPrevious['id'].') n\'est pas clos : importer son FEC avec status=closed.');
			}

		}

		// Les journaux extournables se nomment par leur code, comme l'écran les coche : ne sont
		// contre-passées que les écritures des journaux cités, et ils doivent être extournables.
		$journalCodes = [];

		foreach(array_filter(explode(',', (string)($arguments['journals'] ?? ''))) as $code) {

			$eJournalCode = \journal\JournalCode::model()
				->select(\journal\JournalCode::getSelection())
				->whereCode(trim($code))
				->get();

			if($eJournalCode->empty() or $eJournalCode['isReversable'] === FALSE) {
				throw new \Exception('Journal '.$code.' introuvable ou non extournable.');
			}

			$journalCodes[] = (string)$eJournalCode['id'];

		}

		$cOperation = \financialYear\OpeningLib::getRetainedEarnings($eFinancialYearPrevious, $eFinancialYear, '');
		$cOperationResult = \financialYear\OpeningLib::getResultOperation($eFinancialYearPrevious, $eFinancialYear, '', '');
		$summary = \financialYear\OpeningLib::summarizeOpening($cOperation, $cOperationResult);

		[$cJournalCode, $ccOperationReversed] = \financialYear\OpeningLib::getReversableData($eFinancialYearPrevious, $eFinancialYear, '');

		$out('  à-nouveaux : '.count($cOperation).' ligne(s), débit '.self::money($summary['debit'] ?? 0).', crédit '.self::money($summary['credit'] ?? 0).($summary['isBalanced'] ? ', équilibrés' : ', DÉSÉQUILIBRÉS'));
		$out('  résultat '.substr($eFinancialYearPrevious['startDate'], 0, 4).' : '.self::money(\overview\IncomeStatementLib::computeResult($eFinancialYearPrevious)).' ('.count($cOperationResult).' ligne(s))');

		foreach($cJournalCode as $eJournalCode) {
			$nReversed = $ccOperationReversed->offsetExists($eJournalCode['id']) ? count($ccOperationReversed[$eJournalCode['id']]) : 0;
			$out('  journal '.$eJournalCode['code'].' extournable : '.$nReversed.' ligne(s)'.(in_array((string)$eJournalCode['id'], $journalCodes) ? ', contre-passées' : ', ignorées (absent de journals=)'));
		}

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour écrire l\'ouverture.');
			return;
		}

		$fw = new \FailWatch();

		\financialYear\FinancialYearLib::openFinancialYear($eFinancialYear, $journalCodes);

		$fw->validate();

		\financialYear\DocumentLib::regenerateAll($eStructure, $eFinancialYear, [\financialYear\DocumentLib::OPENING, \financialYear\DocumentLib::OPENING_DETAILED]);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

		$out('Ouverture écrite : exercice '.$eFinancialYear['status'].', bilan d\'ouverture '.($eFinancialYear['hasOpeningBalance'] ? 'posé' : 'absent').', PDF d\'ouverture mis en file.');

		return;

	}

	/**
	 * Le FEC d'un exercice que OTF a déjà ouvert porte ses propres à-nouveaux, et le cabinet y
	 * affecte le résultat à sa façon (une structure solde ses comptes de l'exploitant vers le capital
	 * individuel 1012, là où l'ouverture de OTF crédite le 108). Garder les deux doublerait le
	 * bilan d'ouverture ; garder celui de OTF ferait mentir le fichier. L'ouverture est donc
	 * retirée avant l'import, et le FEC en apporte une autre.
	 *
	 * Le produit n'offre pas ce geste : Operation::acceptWrite() refuse toute écriture d'à-nouveau,
	 * et c'est voulu pour un exercice tenu dans OTF. Ce retrait ne se justifie que sur un exercice
	 * qui ne porte rien d'autre que son ouverture, ce que l'étape vérifie avant d'écrire.
	 */
	public static function unopen(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out(str_repeat('=', 78));

		if($eFinancialYear->isClosed()) {
			throw new \Exception('L\'exercice '.$year.' est clos : son ouverture ne se retire pas.');
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'date', 'isOpening', 'accountLabel', 'amount', 'type', 'number'])
			->whereFinancialYear($eFinancialYear)
			->getCollection();

		$cOperationOpening = $cOperation->find(fn($e) => str_ends_with($e['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED));
		$cOperationOther = $cOperation->find(fn($e) => str_ends_with($e['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED) === FALSE);

		$out('  écritures d\'ouverture : '.$cOperationOpening->count().' ligne(s)');
		$out('  autres écritures       : '.$cOperationOther->count().' ligne(s)');

		if($cOperationOther->notEmpty()) {
			throw new \Exception('L\'exercice '.$year.' porte '.$cOperationOther->count().' écriture(s) hors ouverture : rien n\'est retiré.');
		}

		if($cOperationOpening->notEmpty() and $cOperationOpening->find(fn($e) => $e['date'] !== $eFinancialYear['startDate'])->notEmpty()) {
			throw new \Exception('Une écriture d\'ouverture n\'est pas datée du '.$eFinancialYear['startDate'].' : rien n\'est retiré.');
		}

		if($cOperationOpening->find(fn($e) => $e['number'] !== NULL)->notEmpty()) {
			throw new \Exception('L\'ouverture de '.$year.' porte des écritures validées : rien n\'est retiré.');
		}

		$hashes = array_values(array_unique($cOperationOpening->getColumn('hash')));

		foreach($hashes as $hash) {
			$out('  groupe '.$hash.' · '.$cOperationOpening->find(fn($e) => $e['hash'] === $hash)->count().' ligne(s)');
		}

		// Un justificatif suit le groupe par son hash, comme dans duplicate() : retirer l'ouverture le
		// détacherait sans le dire, et c'est à la structure de le détacher d'abord.
		if($hashes !== []) {

			$cProofOperation = \proof\Operation::model()
				->select(['hash', 'proof'])
				->whereHash('IN', $hashes)
				->getCollection();

			if($cProofOperation->notEmpty()) {
				throw new \Exception('L\'ouverture de '.$year.' porte '.$cProofOperation->count().' justificatif(s) rattaché(s) : rien n\'est retiré.');
			}

		}

		$cDocument = \financialYear\Document::model()
			->select(['type', 'generation'])
			->whereFinancialYear($eFinancialYear)
			->whereType('IN', [\financialYear\DocumentLib::OPENING, \financialYear\DocumentLib::OPENING_DETAILED])
			->getCollection();

		$out('  documents d\'ouverture : '.$cDocument->count());

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour retirer l\'ouverture.');
			return;
		}

		$contentIds = \financialYear\DocumentLib::getContentIds($eFinancialYear);

		\journal\Operation::model()->beginTransaction();

			foreach($hashes as $hash) {

				// L'affectation du résultat a sa suppression dans le produit, qui défait aussi ce qui
				// désigne son groupe ; les à-nouveaux n'en ont pas, et aucun rapprochement ni aucune
				// fiche ne peut les désigner sur un exercice qui ne porte rien d'autre. Un justificatif
				// le pourrait, et il a été refusé plus haut.
				if(\journal\OperationLib::isResultAllocationHash($hash)) {
					\journal\OperationLib::deleteResultAllocation($hash);
				} else {
					\journal\Operation::model()
						->whereFinancialYear($eFinancialYear)
						->whereHash($hash)
						->delete();
				}

			}

			// Un document d'ouverture vit et meurt avec l'ouverture qu'il imprime, et ses contenus PDF
			// sont nettoyés après la transaction par clean().
			\financialYear\Document::model()
				->whereFinancialYear($eFinancialYear)
				->whereType('IN', [\financialYear\DocumentLib::OPENING, \financialYear\DocumentLib::OPENING_DETAILED])
				->delete();

			// openDate dit que l'ouverture de OTF a eu lieu, et conditionne l'archivage de ses
			// documents (acceptOpeningArchive()) : un exercice repris depuis un FEC n'en porte pas.
			// Ce n'est pas une propriété qu'on modifie : le produit la pose lui-même en direct à
			// l'ouverture (FinancialYearLib, ImportLib), et FinancialYearLib::update() journaliserait
			// une modification d'exercice que personne n'a faite.
			\financialYear\FinancialYear::model()->update($eFinancialYear, ['openDate' => NULL]);

			\financialYear\FinancialYearLib::recalculateHasOpeningBalance(\financialYear\FinancialYearLib::getById($eFinancialYear['id']));

		\journal\Operation::model()->commit();

		\financialYear\DocumentLib::clean($contentIds);
		\financialYear\FinancialYearLib::deleteCache($eStructure);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

		$out('Ouverture retirée : '.\journal\Operation::model()->whereFinancialYear($eFinancialYear)->count().' écriture(s) restante(s), bilan d\'ouverture '.($eFinancialYear['hasOpeningBalance'] ? 'encore posé' : 'absent').', openDate '.($eFinancialYear['openDate'] ?? 'vide').'.');

		return;

	}

	/**
	 * Une structure qui attend sa reprise essaie souvent l'écran d'import elle-même, et laisse un
	 * import arrêté sur un avertissement ou une correspondance à trancher (chez une structure, #6 en
	 * feedback-requested). Il ne gêne pas la reprise, qui ne le consulte pas, mais la
	 * structure pourrait le terminer après la reprise et écrire le même FEC une seconde fois.
	 * On le retire par le geste « Annuler » de l'écran (financialYear/fec.p.php, doCancel).
	 */
	public static function cancel(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate']);
		$out(str_repeat('=', 78));

		$cImport = \financialYear\ImportLib::getByFinancialYear($eFinancialYear)
			->find(fn($eImport) => $eImport->acceptCancel());

		if($cImport->empty()) {
			$out('  aucun import en attente');
			return;
		}

		foreach($cImport as $eImport) {

			$out('  import #'.$eImport['id'].' '.$eImport['filename'].' du '.$eImport['createdAt'].' · '.$eImport['status'].($write ? ' → annulé' : ' à annuler'));

			if($write === FALSE) {
				continue;
			}

			$fw = new \FailWatch();

			$eImport->build(['status'], ['status' => \financialYear\Import::CANCELLED]);

			$fw->validate();

			\financialYear\ImportLib::update($eImport, ['status']);

			$fw->validate();

			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_CANCEL, $eImport);

		}

		return;

	}

	/**
	 * Une structure clôt parfois vide l'exercice que le cabinet a tenu, pour ouvrir le suivant dans
	 * OTF (chez une structure, 2025 clos le 15/08/2026 sans une écriture). La tenue ne se change plus sur un
	 * exercice clos (getPropertiesUpdate()), et le FEC impose l'engagement dès qu'il porte des
	 * rattachements : on rouvre donc par le geste « Rouvrir » de l'écran (financialYear/index.p.php,
	 * doReopen), sous ses conditions (acceptReOpen()), et l'import en status=closed le refermera.
	 * Un exercice clos qui porte des écritures n'est pas de ce cas : il a été tenu dans OTF, et
	 * la reprise ne s'y substitue pas.
	 */
	public static function reopen(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {


		self::getUser($eStructure, $arguments, $write, $out);

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year, $arguments['endDate'] ?? NULL);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out(str_repeat('=', 78));

		if($eFinancialYear->isClosed() === FALSE) {
			$out('  déjà ouvert');
			return;
		}

		$operations = \journal\OperationLib::countByFinancialYear($eFinancialYear);

		if($operations > 0) {
			throw new \Exception('L\'exercice '.$year.' porte '.$operations.' écriture(s) : il a été tenu dans OTF, il ne se rouvre pas pour une reprise.');
		}

		if($eFinancialYear->acceptReOpen() === FALSE) {
			throw new \Exception('L\'écran refuserait de rouvrir l\'exercice '.$year.' (acceptReOpen()).');
		}

		if($write === FALSE) {
			$out('  clos le '.$eFinancialYear['closeDate'].' sans écriture, à rouvrir');
			return;
		}

		\financialYear\FinancialYearLib::reopen($eFinancialYear);

		$eFinancialYear = \financialYear\FinancialYearLib::getById($eFinancialYear['id']);

		$out('  rouvert · '.$eFinancialYear['status']);

		return;

	}

	/**
	 * Un FEC sans CompAuxNum ne fait créer aucun tiers (ImportLib::extractThirdParties()), alors que
	 * beaucoup de cabinets (ISTEA, Cerfrance) remplissent CompAuxLib sur chaque ligne, en étiquette
	 * libre : un fournisseur ou un client le plus souvent, mais aussi « A NOUVEAU », « TVA »,
	 * « DOTATIONS AMORTS », « BANQUE ». Le tri demande un jugement, il se lit donc dans un fichier :
	 *
	 *   {
	 *     "exclure":   ["<libellé qui n'est pas un tiers>"],
	 *     "alias":     {"<libellé>": "<nom du tiers>"},
	 *     "tiers":     ["<libellé gardé tel quel comme nom>"],
	 *     "distincts": {"<nom>": ["<tiers de la structure à garder séparé>"]},
	 *     "acomptes":  ["<nom dont le règlement sans facture est un acompte>"]
	 *   }
	 *
	 * Avec comptes=1, un FEC qui donne à chaque tiers son sous-compte de 401 ou de 411 (Isacompta) se
	 * classe de même, par le libellé de ce compte, et toute l'écriture prend le tiers qu'elle nomme seul.
	 *
	 * Les tiers sont créés par leur nom, sans numéro de compte. Sont rattachées les lignes de chaque
	 * import terminé, retrouvées dans le FEC que l'import conserve, les extournes que l'ouverture
	 * de l'exercice suivant en a tirées et les à-nouveaux de 401, de 404 et de 411 qu'elle a reportés
	 * ligne à ligne et qui sont restés sans tiers. Les à-nouveaux cumulés restent sans tiers : une
	 * ligne par compte n'en porte pas un seul. Une écriture qui porte déjà un tiers le garde, l'étape
	 * se relance donc sans effet. Un tiers qui n'a que des règlements peut ensuite perdre son nom sur un compte,
	 * ou arrêter l'étape tant que le classement n'a pas tranché (stripSettlementThirdParties()).
	 *
	 * Une écriture validée d'un exercice ouvert ne reçoit que le nom écrit tel quel dans la sienne au fichier : c'est
	 * rendre à l'enregistrement ce qu'il précisait (PCG art. 1032-1). Celui d'un alias, ou d'un tiers existant qui
	 * s'écrit autrement, est une interprétation, et une ligne écrite par l'ouverture n'est pas au fichier : elles restent
	 * sans tiers. Un exercice clos dans OTF n'en reçoit aucun : son bilan, arrêté, se juge tiers par tiers. Un exercice
	 * clos par son import les reçoit tous, ceux d'un alias compris, mais un nom proche d'un tiers existant s'y tranche.
	 *
	 * Sur un compte 401, 404 ou 411, que le bilan juge tiers par tiers, un tiers a son nom sur toutes les écritures, ou sur
	 * aucune : quand l'une d'elles est figée sans lui, les autres restent sans tiers, dans tous les exercices, à-nouveaux
	 * et extournes compris. Nommé une année et pas la suivante, il ferait diverger le bilan d'ouverture du bilan de
	 * clôture (PCG art. 112-2), et sa facture ne se compenserait plus avec son règlement. Sur un autre compte, seule
	 * l'écriture figée reste sans tiers. Un nom déjà en base ne bouge pas.
	 *
	 * Le journal des événements garde chaque nom posé sur une écriture validée ou dans un exercice clos par son import,
	 * avec le libellé du fichier et d'où vient le nom, de ce libellé ou du classement.
	 */
	public static function tiers(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$cFinancialYear = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::getSelection())
			->sort(['startDate' => SORT_ASC])
			->getCollection(index: 'id');

		$path = $arguments['tiers'] ?? NULL;

		if($path !== NULL and is_readable($path) === FALSE) {
			throw new \Exception('Classement des tiers illisible : '.$path);
		}

		$rules = ($path === NULL)
			? ['exclure' => [], 'alias' => [], 'tiers' => []]
			: json_decode(file_get_contents($path), TRUE, flags: JSON_THROW_ON_ERROR);

		$exclude = array_fill_keys($rules['exclure'], TRUE);
		$aliases = $rules['alias'];
		$names = array_fill_keys($rules['tiers'], TRUE);
		$distinct = $rules['distincts'] ?? [];
		$advances = $rules['acomptes'] ?? [];

		$overlap = array_intersect_key($exclude, $aliases) + array_intersect_key($exclude, $names) + array_intersect_key($aliases, $names);

		if($overlap !== []) {
			throw new \Exception('Le classement range deux fois : '.implode(', ', array_keys($overlap)));
		}

		$cImport = \financialYear\Import::model()
			->select(['id', 'content', 'financialYear'])
			->whereStatus(\financialYear\Import::DONE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$key = fn(string ...$parts) => implode('|', $parts);
		$amountKey = fn(float $amount) => number_format($amount, 2, '.', '');
		$opposite = fn(string $type) => $type === \journal\Operation::DEBIT ? \journal\Operation::CREDIT : \journal\Operation::DEBIT;

		// Par exercice : [clé de la ligne => [['name' => nom du tiers ou NULL, 'label' => libellé du fichier qui le donne,
		// 'isVerbatim' => ce libellé est le nom, 'import' => l'import], …]] dans l'ordre du fichier
		$fecByYear = [];

		// [libellé non classé => [lignes, comptes touchés, un libellé d'écriture]]
		$unclassified = [];

		$financialYearsClosedByImport = self::getFinancialYearsClosedByImport();

		$byAccount = (($arguments['comptes'] ?? NULL) === '1');
		$prefixes = array_values(\thirdParty\ThirdParty::ACCOUNT_NUMBER_PREFIXES);

		foreach($cImport as $eImport) {

			$eFinancialYear = $cFinancialYear[$eImport['financialYear']['id']];

			$lines = \financialYear\ImportLib::getContentLines($eImport['content']);
			$delimiter = \financialYear\ImportLib::extractDelimiter($eImport['content']);
			$headerCols = explode($delimiter, array_shift($lines));
			$headerModel = \financialYear\ImportLib::extractModel($headerCols);

			$rows = [];

			// [écriture (ImportLib::getEntryKey()) => [nom du tiers => le libellé du fichier qui le donne]], pour comptes=1
			$namesByEntry = [];

			foreach($lines as $line) {

				[$journalCode, , $entryNumber, $date, $accountLabel, $accountName, $auxiliaryNumber, $label, $document, , $description, $debit, $credit] = \financialYear\ImportLib::extractLineElements($delimiter, $line, $headerCols, $headerModel);

				// Mêmes lectures que treatImport(), pour retomber sur ce qu'il a écrit.
				$date = \preaccounting\FecLib::toDate($date);

				if(\financialYear\FinancialYearLib::isDateInFinancialYear($date, $eFinancialYear) === FALSE) {
					continue;
				}

				$amount = round((float)str_replace(',', '.', $debit) - (float)str_replace(',', '.', $credit), 2);
				$type = $amount >= 0 ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;

				$label = trim($label);

				// Isacompta n'écrit ni CompAuxNum ni CompAuxLib : chaque tiers a son sous-compte de 401 ou
				// de 411, et son nom est le libellé de ce compte. Le collectif seul (401, 41100000) n'en
				// nomme aucun.
				$prefix = array_find($prefixes, fn($prefix) => str_starts_with($accountLabel, $prefix));

				if(
					$byAccount and
					$label === '' and
					$prefix !== NULL and
					trim(mb_substr($accountLabel, mb_strlen($prefix)), '0') !== ''
				) {
					$label = trim($accountName);
				}

				// Un CompAuxNum fait créer son tiers à l'import, avec son numéro de compte, mais seulement à
				// l'engagement (ImportLib::extractThirdParties()) : en trésorerie, son libellé se classe ici.
				$hasAuxiliaryThirdParty = (trim($auxiliaryNumber) !== '' and $eFinancialYear['accountingType'] === \financialYear\FinancialYear::ACCRUAL);

				$isVerbatim = isset($names[$label]);

				if($label === '' or $hasAuxiliaryThirdParty or isset($exclude[$label])) {
					$name = NULL;
				} else if(isset($aliases[$label])) {
					$name = $aliases[$label];
				} else if($isVerbatim) {
					$name = $label;
				} else {
					$unclassified[$label]['lines'] = ($unclassified[$label]['lines'] ?? 0) + 1;
					$unclassified[$label]['accounts'][mb_substr($accountLabel, 0, 3)] = TRUE;
					$unclassified[$label]['example'] ??= mb_substr(trim($description), 0, 30);
					$name = NULL;
				}

				$entry = \financialYear\ImportLib::getEntryKey(trim($journalCode), trim($entryNumber), $date);

				if($name !== NULL and ($isVerbatim or isset($namesByEntry[$entry][$name]) === FALSE)) {
					$namesByEntry[$entry][$name] = $label;
				}

				$rows[] = [$entry, $hasAuxiliaryThirdParty, $name, $label, $date, $accountLabel, trim($document), trim($description), $type, $amountKey(abs($amount))];

			}

			foreach($rows as [$entry, $hasAuxiliaryThirdParty, $name, $label, $date, $accountLabel, $document, $description, $type, $amount]) {

				// Seule la ligne du sous-compte nomme le tiers : les autres lignes de son écriture le
				// reçoivent aussi, comme chez un cabinet qui écrit CompAuxLib sur chaque ligne. Une écriture
				// qui nomme plusieurs tiers (à-nouveaux, OD de lettrage) ne le donne qu'à leurs lignes.
				if(
					$byAccount and
					$name === NULL and
					$hasAuxiliaryThirdParty === FALSE and
					count($namesByEntry[$entry] ?? []) === 1
				) {
					$name = array_key_first($namesByEntry[$entry]);
					$label = $namesByEntry[$entry][$name];
				}

				$fecByYear[$eFinancialYear['id']][$key($date, $accountLabel, $document, $description, $type, $amount)][] = ['name' => $name, 'label' => $label, 'isVerbatim' => isset($names[$label]), 'import' => $eImport];

			}

		}

		if($unclassified !== []) {

			ksort($unclassified);

			$out(count($unclassified).' libellé(s) à classer (libellé, lignes, comptes, exemple) :');

			foreach($unclassified as $label => $detail) {
				$out('  '.implode("\t", [$label, $detail['lines'], implode(',', array_keys($detail['accounts'])), $detail['example']]));
			}

			if($path === NULL) {
				return;
			}

			throw new \Exception(count($unclassified).' libellé(s) absent(s) de '.$path.', rien n\'est écrit.');

		}

		$select = ['id', 'financialYear', 'hash', 'date', 'accountLabel', 'document', 'documentDate', 'description', 'type', 'amount', 'thirdParty', 'letteredAt', 'number', 'import'];

		// Ce que l'ouverture recopie d'une ligne ouverte sur son à-nouveau (OpeningLib::applyThirdPartyDetail())
		$openingKey = fn(\journal\Operation $eOperation) => $key($eOperation['accountLabel'], trim($eOperation['document'] ?? ''), $eOperation['documentDate'] ?? $eOperation['date'], trim($eOperation['description']), $eOperation['type'], $amountKey($eOperation['amount']));

		// [id de l'écriture => ce que sa ligne du fichier dit du tiers, comme dans $fecByYear]. Une extourne et un
		// à-nouveau prennent ce que dit la ligne dont l'ouverture les a tirés.
		$sources = [];
		$cOperationAll = new \Collection();

		// [exercice => ['count', 'reversed' => nombre d'extournes, 'openings' => ids des à-nouveaux, 'eFinancialYearNext']]
		$matches = [];

		foreach($fecByYear as $financialYearId => $fecByKey) {

			$eFinancialYear = $cFinancialYear[$financialYearId];

			$cOperation = \journal\Operation::model()
				->select($select)
				->whereFinancialYear($eFinancialYear)
				->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
				->sort(['id' => SORT_ASC])
				->getCollection();

			$unmatched = [];

			foreach($cOperation as $eOperation) {

				$operationKey = $key($eOperation['date'], $eOperation['accountLabel'], trim($eOperation['document'] ?? ''), trim($eOperation['description']), $eOperation['type'], $amountKey($eOperation['amount']));

				if(($fecByKey[$operationKey] ?? []) === []) {
					$unmatched[] = '#'.$eOperation['id'].' '.$operationKey;
					continue;
				}

				// Deux fichiers importés dans le même exercice peuvent avoir la même ligne sous deux noms : l'écriture prend
				// celle de son import, inconnu d'une écriture importée avant que journal\Operation.import ne le dise
				$position = array_find_key($fecByKey[$operationKey], fn(array $row) => $eOperation['import']->is($row['import'])) ?? array_key_first($fecByKey[$operationKey]);

				$sources[$eOperation['id']] = $fecByKey[$operationKey][$position];
				unset($fecByKey[$operationKey][$position]);

			}

			if($unmatched !== []) {
				throw new \Exception(count($unmatched).' écriture(s) de l\'exercice '.$eFinancialYear->getLabel().' sans ligne au FEC, rien n\'est écrit : '.implode(' · ', array_slice($unmatched, 0, 5)));
			}

			$cOperationAll->mergeCollection($cOperation);

			$nextStartDate = date('Y-m-d', strtotime($eFinancialYear['endDate'].' +1 day'));
			$eFinancialYearNext = $cFinancialYear->find(fn($e) => $e['startDate'] === $nextStartDate, limit: 1, default: new \financialYear\FinancialYear());

			$reversed = 0;
			$openings = [];

			if($eFinancialYearNext->notEmpty()) {

				// [clé de l'extourne qu'une ligne a pu produire, dont la date et la pièce ne sont plus les siennes => [id de la ligne, …]]
				$operationsByReversedKey = [];

				foreach($cOperation as $eOperation) {
					$operationsByReversedKey[$key($eOperation['accountLabel'], trim(\financialYear\OpeningReversalLib::getDescription($eOperation['description'], $eFinancialYear)), $opposite($eOperation['type']), $amountKey($eOperation['amount']))][] = $eOperation['id'];
				}

				$cOperationReversed = \journal\Operation::model()
					->select($select)
					->whereFinancialYear($eFinancialYearNext)
					->whereDate($eFinancialYearNext['startDate'])
					->whereIsOpening(FALSE)
					->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
					->whereDescription('LIKE', '%'.\financialYear\OpeningReversalLib::getDescriptionSuffix($eFinancialYear))
					->sort(['id' => SORT_ASC])
					->getCollection();

				foreach($cOperationReversed as $eOperation) {

					$operationKey = $key($eOperation['accountLabel'], trim($eOperation['description']), $eOperation['type'], $amountKey($eOperation['amount']));

					if(($operationsByReversedKey[$operationKey] ?? []) === []) {
						throw new \Exception('Extourne #'.$eOperation['id'].' de l\'exercice '.$eFinancialYearNext->getLabel().' sans ligne d\'origine au FEC, rien n\'est écrit : '.$operationKey);
					}

					$sources[$eOperation['id']] = $sources[array_shift($operationsByReversedKey[$operationKey])];
					$reversed++;

				}

				$cOperationAll->mergeCollection($cOperationReversed);

				// Quand l'ouverture reporte chaque ligne ouverte d'un compte de tiers en un à-nouveau qui la recopie,
				// tiers compris (OpeningLib::getRetainedEarningsToWrite()), le règlement retrouve cet à-nouveau par
				// son compte, son tiers et sa pièce (LetteringLib::getOpeningKey()). L'ouverture passe avant cette
				// étape : l'à-nouveau d'une ligne du FEC a été écrit sans tiers et reçoit ici celui de sa ligne, sans
				// quoi il ne lui répond plus.
				// Un à-nouveau groupé, une ligne par compte, ne recopie aucune ligne et ne répond à aucune clé.

				// [clé de la ligne ouverte => [la ligne, …]]
				$operationsByOpeningKey = [];

				foreach($cOperation as $eOperation) {

					// Une ligne lettrée est soldée : l'ouverture ne la reporte pas (OperationLib::getThirdPartyForOpening()).
					if($eOperation['letteredAt'] === NULL) {
						$operationsByOpeningKey[$openingKey($eOperation)][] = $eOperation;
					}

				}

				$cOperationOpening = \journal\Operation::model()
					->select($select)
					->whereFinancialYear($eFinancialYearNext)
					->whereDate($eFinancialYearNext['startDate'])
					->whereIsOpening(TRUE)
					->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
					->where(\journal\ThirdPartyBalanceLib::getClassesCondition(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES))
					->sort(['id' => SORT_ASC])
					->getCollection();

				// Deux lignes jumelles du FEC, que rien de ce qui est recopié ne distingue, peuvent avoir deux noms, dont un
				// que l'étape ne pose pas. L'à-nouveau qui a déjà son tiers, reçu à l'ouverture ou d'un passage précédent,
				// prend donc d'abord la ligne qui a le même : l'à-nouveau de sa jumelle recevrait sinon ce nom à la relance.
				foreach($cOperationOpening->find(fn($eOperation) => $eOperation['thirdParty']->notEmpty()) as $eOperation) {

					$operationKey = $openingKey($eOperation);
					$position = array_find_key($operationsByOpeningKey[$operationKey] ?? [], fn(\journal\Operation $eOperationSource) => $eOperationSource['thirdParty']->is($eOperation['thirdParty']));

					if($position !== NULL) {
						unset($operationsByOpeningKey[$operationKey][$position]);
					}

				}

				foreach($cOperationOpening->find(fn($eOperation) => $eOperation['thirdParty']->empty()) as $eOperation) {

					$operationKey = $openingKey($eOperation);

					// Aucune ligne du FEC ne lui répond.
					if(($operationsByOpeningKey[$operationKey] ?? []) === []) {
						continue;
					}

					$sources[$eOperation['id']] = $sources[array_shift($operationsByOpeningKey[$operationKey])['id']];
					$openings[] = $eOperation['id'];

				}

				$cOperationAll->mergeCollection($cOperationOpening);

			}

			$matches[$financialYearId] = ['count' => $cOperation->count(), 'reversed' => $reversed, 'openings' => $openings, 'eFinancialYearNext' => $eFinancialYearNext];

		}

		$isImport = fn(\journal\Operation $eOperation) => str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT);
		$isOpen = fn(\journal\Operation $eOperation) => $cFinancialYear[$eOperation['financialYear']['id']]['status'] === \financialYear\FinancialYear::OPEN;

		// Une écriture qui ne se modifie plus à l'écran : le nom qu'elle reçoit est gardé au journal des événements
		$isLocked = fn(\journal\Operation $eOperation) => ($eOperation['number'] !== NULL or $isOpen($eOperation) === FALSE);

		// Une écriture validée d'un exercice ouvert, que sa ligne du fichier nomme telle quelle : son nom lui est rendu
		$isRestored = fn(\journal\Operation $eOperation) => (
			$eOperation['number'] !== NULL and
			$isOpen($eOperation) and
			$isImport($eOperation) and
			$sources[$eOperation['id']]['isVerbatim']
		);

		$cOperationSourced = $cOperationAll->find(fn($eOperation) => ($sources[$eOperation['id']]['name'] ?? NULL) !== NULL);
		$cOperationUnnamed = $cOperationSourced->find(fn($eOperation) => $eOperation['thirdParty']->empty());
		$cOperationAttached = $cOperationSourced->find(fn($eOperation) => $eOperation['thirdParty']->notEmpty());

		$cOperationFrozen = $cOperationUnnamed->find(fn($eOperation) => (
			self::isFrozen($eOperation, $cFinancialYear[$eOperation['financialYear']['id']], in_array($eOperation['financialYear']['id'], $financialYearsClosedByImport)) and
			$isRestored($eOperation) === FALSE
		));
		$operationsFrozen = array_fill_keys($cOperationFrozen->getIds(), TRUE);

		// Un tiers saisi à la main ne porte pas le libellé du cabinet (« Crédit Agricole Centre »
		// contre « CREDIT AGRICOLE ») : la recherche par nom exact de getOrCreateByName() le doublerait.
		// Chaque nom est donc comparé, mot à mot après normalizeName(), aux tiers présents avant
		// l'étape. Mêmes mots : le tiers existant est repris, sauf pour un nom que reçoit une écriture qui ne se
		// modifie plus, où ce rapprochement est une décision. Les mots de l'un contenus dans l'autre : de même,
		// l'étape s'arrête tant que le classement n'a pas tranché, par un alias vers le tiers existant ou une
		// entrée "distincts" qui les garde séparés. Un nom que toutes ses écritures ont déjà ne se cherche plus : la
		// structure a pu renommer son tiers. Un nom que seules des écritures figées portent, hors d'un compte de
		// tiers, ne sera posé nulle part et ne retient aucune autre écriture : il ne se tranche pas.
		$namesSourced = array_unique($cOperationUnnamed
			->find(fn($eOperation) => isset($operationsFrozen[$eOperation['id']]) === FALSE or self::isThirdPartyDebtAccount($eOperation['accountLabel']))
			->makeArray(fn($eOperation) => $sources[$eOperation['id']]['name']));
		sort($namesSourced);

		$namesLocked = array_fill_keys($cOperationUnnamed
			->find(fn($eOperation) => isset($operationsFrozen[$eOperation['id']]) === FALSE and $isLocked($eOperation))
			->makeArray(fn($eOperation) => $sources[$eOperation['id']]['name']), TRUE);

		$cThirdPartyExisting = \thirdParty\ThirdParty::model()
			->select(['id', 'name'])
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

		$words = function(string $name): array {
			$list = array_unique(\thirdParty\ThirdPartyLib::normalizeName($name));
			sort($list);
			return $list;
		};

		$existingWords = [];
		$existingKeys = [];
		$existingCharacters = [];

		foreach($cThirdPartyExisting as $eThirdPartyExisting) {
			$existingCharacters[$eThirdPartyExisting['id']] = self::getNameCharacters($eThirdPartyExisting['name']);
			$existingWords[$eThirdPartyExisting['id']] = $words($eThirdPartyExisting['name']);
			$existingKeys[$eThirdPartyExisting['id']] = \thirdParty\ThirdPartyLib::getNameKey($eThirdPartyExisting['name']);
		}

		// [nom => tiers existant retrouvé par son nom ou ses mots]
		$resolved = [];
		$conflicts = [];

		foreach($namesSourced as $name) {

			$nameWords = $words($name);
			$nameLetters = \thirdParty\ThirdPartyLib::getNameKey($name);
			$nameCharacters = self::getNameCharacters($name);

			// Le même nom d'abord : « Coop 2 » existe peut-être à côté de « Coop 1 », qui a la même clé. Écrit de
			// plusieurs façons parmi les tiers existants, il est à trancher, sauf si l'une est la sienne à la casse près.
			$cThirdPartySame = $cThirdPartyExisting->find(fn($eThirdPartyExisting) => (
				$existingCharacters[$eThirdPartyExisting['id']] === $nameCharacters and
				in_array($eThirdPartyExisting['name'], $distinct[$name] ?? [], TRUE) === FALSE
			));

			if($cThirdPartySame->count() > 1) {

				$cThirdPartyCase = $cThirdPartySame->find(fn($eThirdPartyExisting) => mb_strtolower($eThirdPartyExisting['name']) === mb_strtolower($name));

				if($cThirdPartyCase->count() !== 1) {

					foreach($cThirdPartySame as $eThirdPartyExisting) {
						$conflicts[] = $name.' ≈ '.$eThirdPartyExisting['name'].' (#'.$eThirdPartyExisting['id'].')';
					}

					continue;

				}

				$cThirdPartySame = $cThirdPartyCase;

			}

			$eThirdPartyResolved = $cThirdPartySame->empty() ? new \thirdParty\ThirdParty() : $cThirdPartySame->first();

			// Même clé ThirdPartyLib::getNameKey() (mêmes mots, ou mêmes lettres une fois les mots collés, un chiffre
			// valant une espace) : le tiers existant est repris d'office. L'étape Tiers de l'import part de la même clé, y
			// ajoute les nombres du nom (ImportLib::getThirdPartyNameKey()) et ne rattache d'avance que le même nom : elle
			// se juge à l'écran, la reprise par son classement.
			if($eThirdPartyResolved->empty() and $nameLetters !== '' and isset($namesLocked[$name]) === FALSE) {
				$eThirdPartyResolved = $cThirdPartyExisting->find(fn($eThirdPartyExisting) => (
					$existingKeys[$eThirdPartyExisting['id']] === $nameLetters and
					in_array($eThirdPartyExisting['name'], $distinct[$name] ?? [], TRUE) === FALSE
				), limit: 1, default: new \thirdParty\ThirdParty());
			}

			if($eThirdPartyResolved->notEmpty()) {
				$resolved[$name] = $eThirdPartyResolved;
				continue;
			}

			if($nameWords === []) {
				continue;
			}

			foreach($cThirdPartyExisting as $eThirdPartyExisting) {

				$candidateWords = $existingWords[$eThirdPartyExisting['id']];

				if($candidateWords === []) {
					continue;
				}

				// Un nom contenu dans l'autre (« BIOCOOP » et « BIOCOOP Checy ») : un mot seul en commun
				// (« SARL », « Val de Loire ») ne dit rien. Les lettres collées aussi, un cabinet écrivant
				// souvent sans espace (« BIOCOOPCHECY ») ; en deçà de cinq lettres, une inclusion ne dit
				// rien (« msa » dans « gsmsandillon »).
				$candidateLetters = implode('', $candidateWords);

				$contained = (
					array_diff($nameWords, $candidateWords) === [] or
					array_diff($candidateWords, $nameWords) === [] or
					(mb_strlen($candidateLetters) >= 5 and str_contains($nameLetters, $candidateLetters)) or
					(mb_strlen($nameLetters) >= 5 and str_contains($candidateLetters, $nameLetters))
				);

				if($contained and in_array($eThirdPartyExisting['name'], $distinct[$name] ?? [], TRUE) === FALSE) {
					$conflicts[] = $name.' ≈ '.$eThirdPartyExisting['name'].' (#'.$eThirdPartyExisting['id'].')';
				}

			}

		}

		// Deux noms du fichier désignent le même tiers quand ils mènent à la même fiche, ou à deux fiches à créer qui ne
		// diffèrent que par l'écriture du nom.
		$thirdPartyKey = function(\journal\Operation $eOperation) use($key, $sources, $resolved): string {
			$name = $sources[$eOperation['id']]['name'];
			return $key($eOperation['accountLabel'], isset($resolved[$name]) ? '#'.$resolved[$name]['id'] : self::getNameCharacters($name));
		};

		// [« compte|tiers » => TRUE] des tiers qu'une écriture figée du compte ne peut pas recevoir, sur les seuls comptes
		// que le bilan juge tiers par tiers
		$thirdPartiesFrozen = array_fill_keys($cOperationFrozen
			->find(fn($eOperation) => self::isThirdPartyDebtAccount($eOperation['accountLabel']))
			->makeArray($thirdPartyKey), TRUE);

		$cOperationNamed = $cOperationUnnamed->find(fn($eOperation) => (
			isset($operationsFrozen[$eOperation['id']]) === FALSE and
			isset($thirdPartiesFrozen[$thirdPartyKey($eOperation)]) === FALSE
		));
		$operationsNamed = array_fill_keys($cOperationNamed->getIds(), TRUE);
		$namesNamed = array_fill_keys($cOperationNamed->makeArray(fn($eOperation) => $sources[$eOperation['id']]['name']), TRUE);

		// Un nom déjà en base ne bouge pas, même quand une écriture figée du même tiers reste sans lui sur le compte
		$cOperationApart = $cOperationAll->find(fn($eOperation) => (
			$eOperation['thirdParty']->notEmpty() and
			isset($thirdPartiesFrozen[$key($eOperation['accountLabel'], '#'.$eOperation['thirdParty']['id'])])
		));

		foreach($matches as $financialYearId => ['count' => $count, 'reversed' => $reversed, 'openings' => $openings, 'eFinancialYearNext' => $eFinancialYearNext]) {

			$opened = count(array_intersect_key(array_fill_keys($openings, TRUE), $operationsNamed));

			$out('Exercice '.$cFinancialYear[$financialYearId]->getLabel().' : '.$count.' écriture(s) appariée(s)'.($reversed > 0 ? ', '.$reversed.' extourne(s) en '.$eFinancialYearNext->getLabel() : '').($opened > 0 ? ', '.$opened.' à-nouveau(x) de tiers en '.$eFinancialYearNext->getLabel().($eFinancialYearNext->isClosed() ? ', exercice clos' : ', exercice ouvert') : ''));

		}

		$namesUnnamed = array_map(fn(array $source) => $source['name'], $sources);

		foreach($cFinancialYear as $eFinancialYear) {

			$ids = $cOperationUnnamed
				->find(fn($eOperation) => $eOperation['financialYear']->is($eFinancialYear) and isset($operationsNamed[$eOperation['id']]) === FALSE)
				->getIds();

			$idsFrozen = array_filter($ids, fn(int $id) => isset($operationsFrozen[$id]));
			$idsHeld = array_diff($ids, $idsFrozen);

			if($idsFrozen !== []) {
				$out('Exercice '.$eFinancialYear->getLabel().' : '.count($idsFrozen).' écriture(s) figée(s), laissée(s) sans tiers : #'.implode(', #', $idsFrozen));
				self::describeUnnamedBalances($cOperationUnnamed->find(fn($eOperation) => in_array($eOperation['id'], $idsFrozen)), $namesUnnamed, $out);
			}

			if($idsHeld !== []) {
				$out('Exercice '.$eFinancialYear->getLabel().' : '.count($idsHeld).' écriture(s) laissée(s) sans tiers, une écriture du même tiers étant figée sur leur compte : #'.implode(', #', $idsHeld));
				self::describeUnnamedBalances($cOperationUnnamed->find(fn($eOperation) => in_array($eOperation['id'], $idsHeld)), $namesUnnamed, $out);
			}

			$idsApart = $cOperationApart->find(fn($eOperation) => $eOperation['financialYear']->is($eFinancialYear))->getIds();

			if($idsApart !== []) {
				$out('Exercice '.$eFinancialYear->getLabel().' : '.count($idsApart).' écriture(s) qui gardent leur nom déjà en base, une écriture figée du même tiers restant sans le sien sur leur compte : #'.implode(', #', $idsApart));
			}

		}

		$counts = array_count_values([
			...$cOperationNamed->makeArray(fn($eOperation) => $sources[$eOperation['id']]['name']),
			...$cOperationAttached->makeArray(fn($eOperation) => $sources[$eOperation['id']]['name']),
		]);
		ksort($counts);

		if($conflicts !== []) {
			throw new \Exception(count($conflicts).' nom(s) proche(s) d\'un tiers de la structure, à trancher dans '.$path.' : "distincts" crée un tiers de plus, au nom du fichier, pour les écritures qui peuvent le recevoir ; "alias" prend le tiers existant et laisse sans tiers les écritures d\'un compte 401, 404 ou 411 où l\'une des siennes est validée dans un exercice ouvert. Rien n\'est écrit :'."\n  ".implode("\n  ", $conflicts));
		}

		// À blanc, l'étape écrit de même puis annule : le bilan juge les noms une fois posés, et le compte
		// rendu est celui de l'écriture.
		\journal\Operation::model()->beginTransaction();

		self::lockUnnamedOperations($cFinancialYear, $cOperationNamed, new \Collection(array_intersect_key($resolved, $namesNamed)));

		// Le bilan d'avant l'étape : une fois les noms posés, stripSettlementThirdParties() ne le retrouve plus
		$opposedInitial = self::getOpposedAmounts($cFinancialYear);

		// [nom => le tiers qu'une de ses écritures a déjà]
		$thirdPartiesAttached = [];

		foreach($cOperationAttached as $eOperation) {
			$thirdPartiesAttached[$sources[$eOperation['id']]['name']] = $cThirdPartyExisting[$eOperation['thirdParty']['id']];
		}

		$cThirdParty = [];
		$created = 0;

		foreach($counts as $name => $count) {

			// Seul un nom que l'étape pose peut créer un tiers
			if(isset($namesNamed[$name]) === FALSE) {
				$cThirdParty[$name] = $thirdPartiesAttached[$name];
				$status = 'existant « '.$cThirdParty[$name]['name'].' » #'.$cThirdParty[$name]['id'];
			} else if(isset($resolved[$name])) {
				$cThirdParty[$name] = $resolved[$name];
				$status = 'existant « '.$resolved[$name]['name'].' » #'.$resolved[$name]['id'];
			} else {
				$cThirdParty[$name] = \thirdParty\ThirdPartyLib::getOrCreateByName($name);
				$created++;
				$status = $write ? 'créé #'.$cThirdParty[$name]['id'] : 'à créer';
			}

			$out('  '.str_pad($name, 36).' '.str_pad((string)$count, 5, ' ', STR_PAD_LEFT).' écriture(s)  '.$status);

		}

		foreach($cOperationNamed as $eOperation) {

			// Écriture née d'un import FEC ou de l'ouverture : acceptWrite() la ferme à l'écran, pour ses
			// montants, ses comptes et sa date. Le tiers n'en change aucun, et c'est ce que l'import aurait
			// posé si le cabinet avait exporté un CompAuxNum. build() n'aurait vérifié que l'existence du
			// tiers, qui vient d'être lu ou créé ci-dessus.
			$eOperation['thirdParty'] = $cThirdParty[$sources[$eOperation['id']]['name']];
			\journal\OperationLib::update($eOperation, ['thirdParty']);

		}

		$thirdPartyIds = array_map(fn(\thirdParty\ThirdParty $eThirdParty) => $eThirdParty['id'], $cThirdParty);

		$unresolved = [];

		foreach(self::stripSettlementThirdParties($cFinancialYear, $out, array_values(array_intersect_key($thirdPartyIds, array_fill_keys($advances, TRUE))), $cOperationNamed->getIds(), $opposedInitial) as [$accountLabel, $thirdPartyId, $amount]) {
			$unresolved[] = 'compte '.$accountLabel.', '.(array_search($thirdPartyId, $thirdPartyIds, TRUE) ?: '#'.$thirdPartyId).', '.number_format($amount, 2, ',', ' ');
		}

		// stripSettlementThirdParties() a pu retirer à des écritures le nom que l'étape vient de leur donner
		$countNamed = \journal\Operation::model()
			->whereId('IN', $cOperationNamed->getIds())
			->whereThirdParty('!=', NULL)
			->count();

		$out('Tiers : '.count($counts).' dont '.$created.($write ? ' créé(s)' : ' à créer').' · écritures '.($write ? 'rattachées' : 'à rattacher').' : '.$countNamed.' · déjà rattachées, laissées : '.$cOperationAttached->count());

		$operationsLogged = $cOperationNamed->find($isLocked)->getIds();

		if($operationsLogged !== []) {
			$out('Écritures validées ou d\'un exercice clos qui reçoivent un nom, gardées au journal des événements : '.self::logRestoredThirdParties($cFinancialYear, $operationsLogged, $sources));
		}

		if($unresolved !== []) {

			$message = count($unresolved).' règlement(s) sans facture dans le dernier exercice repris, à trancher dans '.$path.' ("acomptes" si c\'en est un, "alias" vers le nom de la facture, "exclure" sinon, qui retire le nom de tous les comptes, factures comprises)';

			if($write) {
				\journal\Operation::model()->rollBack();
				throw new \Exception($message.', rien n\'est écrit :'."\n  ".implode("\n  ", $unresolved));
			}

			$out($message.' :');

			foreach($unresolved as $line) {
				$out('  '.$line);
			}

		}

		if($write === FALSE) {
			\journal\Operation::model()->rollBack();
			$out('DRY-RUN : relancer avec write=1 pour écrire.');
			return;
		}

		\thirdParty\ThirdPartyLib::rebuildRoles();

		\journal\Operation::model()->commit();

		$out('Tiers écrits.');

		return;

	}

	/**
	 * Un compte collectif de tiers (401, 404, 411), que le bilan juge tiers par tiers
	 * (BalanceSheetLib::getThirdPartyBalances()).
	 */
	public static function isThirdPartyDebtAccount(string $accountLabel): bool {

		return array_any(\account\AccountSetting::THIRD_ACCOUNT_DEBT_CLASSES, fn($class) => str_starts_with($accountLabel, (string)$class));

	}

	/**
	 * Retire le tiers que step=tiers a donné à des règlements sans facture, sur un compte collectif où des tiers
	 * de sens contraire restent au bilan. Rattrape les reprises faites avant que step=tiers ne le fasse lui-même.
	 */
	public static function tiersBalance(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$cFinancialYear = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::getSelection())
			->sort(['startDate' => SORT_ASC])
			->getCollection(index: 'id');

		\journal\Operation::model()->beginTransaction();

		foreach(self::stripSettlementThirdParties($cFinancialYear, $out) as [$accountLabel, $thirdPartyId, $amount]) {
			$out('Compte '.$accountLabel.', tiers #'.$thirdPartyId.' : '.number_format($amount, 2, ',', ' ').' de règlement sans facture dans le dernier exercice repris, laissé tel quel');
		}

		if($write === FALSE) {
			\journal\Operation::model()->rollBack();
			$out('DRY-RUN : relancer avec write=1 pour écrire.');
			return;
		}

		\thirdParty\ThirdPartyLib::rebuildRoles();

		\journal\Operation::model()->commit();

		$out('Tiers retirés.');

	}

	/**
	 * Un cabinet qui écrit CompAuxLib sans CompAuxNum ne tient pas de compte par tiers : la facture d'un
	 * collectif y porte un nom, et ses règlements ceux des adhérents. Le bilan, qui juge les tiers un par un
	 * (PCG art. 112-2), porterait la facture d'un côté et les règlements de l'autre. Sur un compte où des tiers
	 * de sens contraire restent au bilan d'un exercice repris, un tiers qui n'a que des règlements et n'y est pas
	 * soldé perd donc son nom, dans tous les exercices : une seule année le ferait reparaître à la suivante. Le
	 * bilan compense ensuite la part devenue sans tiers (BalanceSheetLib::getThirdPartyBalances()).
	 *
	 * Un tiers qui a une facture ou un avoir à son nom, dans l'un quelconque des exercices, garde le sien quel que
	 * soit le sens de son solde : deux tiers de sens contraire sont le cas normal d'un compte collectif, et retirer
	 * leurs noms les compenserait (C. com., art. L123-19). Un compte dont le bilan ne changerait pas garde aussi ses
	 * noms. Aucun texte ne pose ce critère, le choix est du 2026-12-23 ; il suit le fonctionnement du compte 401
	 * (PCG art. 1214-40), crédité par la facture et débité par le règlement.
	 *
	 * Un à-nouveau du FEC dans le sens d'une facture vaut une facture : le cabinet a pu changer de libellé d'une
	 * année à l'autre, et cette ligne en est alors la seule trace au nom du tiers. Quand le tiers a des écritures sur le
	 * compte l'année d'avant, ses à-nouveaux se jugent ensemble et ne comptent que pour ce qu'ils ajoutent, dans ce sens,
	 * au solde de même sens de la clôture : ils détaillent des pièces, et celles d'avant se jugent où elles sont écrites.
	 *
	 * Gardent aussi leur nom partout le tiers dont une écriture du compte ne peut pas changer
	 * (isRepriseOperation()), celui que le cabinet tenait en compte auxiliaire, et celui que nomme un à-nouveau du
	 * FEC quand l'exercice d'avant n'est pas repris : sa facture est antérieure au premier FEC.
	 *
	 * Un règlement du dernier exercice repris peut être un acompte, dont la facture n'est pas arrivée : rien ne
	 * change, et l'appelant le reçoit pour le faire trancher. $advances porte les tiers déjà tranchés comme tels.
	 *
	 * $operationsAssigned porte les écritures que l'appelant vient de nommer dans sa transaction : leur retirer ce
	 * nom revient à ne pas le poser, une écriture validée comprise. $opposedInitial porte alors getOpposedAmounts()
	 * d'avant ces noms : c'est à lui que le compte rendu compare le bilan. Ces noms se jugent encore, une fois les
	 * règlements retirés, sur l'égalité de la clôture et de l'ouverture (stripUncarriedThirdParties()).
	 *
	 * S'exécute dans la transaction de l'appelant. Ni montant, ni compte, ni date ne bougent, et le journal des
	 * événements garde, par exercice, le tiers que chaque écriture portait.
	 *
	 * @param int[] $advances
	 * @param int[] $operationsAssigned
	 * @param ?array<int, array<string, float>> $opposedInitial
	 * @return array<array{string, int, float}> Compte, tiers et montant de chaque règlement à trancher
	 */
	public static function stripSettlementThirdParties(\Collection $cFinancialYear, \Closure $out, array $advances = [], array $operationsAssigned = [], ?array $opposedInitial = NULL): array {

		$cFinancialYearImported = self::getFinancialYearsImported($cFinancialYear);

		if($cFinancialYearImported->empty()) {
			$out('Comptes : 0 · écritures : 0 · à l\'actif et au passif du bilan : 0,00 · après l\'étape : 0,00');
			return [];
		}

		$opposedBefore = self::getOpposedAmounts($cFinancialYear);

		[$cOperation, $unresolved] = self::getSettlementOperations($cFinancialYear, $cFinancialYearImported->getIds(), self::getOverpaidThirdParties($cFinancialYearImported, $opposedBefore), $advances, $operationsAssigned);

		$thirdParties = [];

		foreach($cOperation as $eOperation) {

			$thirdParties[$eOperation['id']] = $eOperation['thirdParty'];

			// Écriture née d'un import FEC ou de l'ouverture : acceptWrite() la ferme à l'écran. Le tiers
			// ne change ni montant, ni compte, ni date, et c'est l'état de l'écriture avant step=tiers.
			// build() ne vérifierait que l'existence du tiers, et il n'y en a plus.
			$eOperation['thirdParty'] = new \thirdParty\ThirdParty();
			\journal\OperationLib::update($eOperation, ['thirdParty']);

		}

		$opposedAfter = ($cOperation->empty() ? $opposedBefore : self::getOpposedAmounts($cFinancialYearImported));

		$accounts = [];

		foreach($cFinancialYearImported as $eFinancialYear) {

			foreach($opposedBefore[$eFinancialYear['id']] as $accountLabel => $amount) {

				if($amount !== ($opposedAfter[$eFinancialYear['id']][$accountLabel] ?? 0.0)) {
					$accounts[$accountLabel] = TRUE;
				}

			}

		}

		// La part déjà sans tiers du compte absorbait ces règlements : le bilan est le même sans leur nom, qui revient
		$cOperationIdle = $cOperation->find(fn($eOperation) => isset($accounts[$eOperation['accountLabel']]) === FALSE);

		foreach($cOperationIdle as $eOperation) {
			$eOperation['thirdParty'] = $thirdParties[$eOperation['id']];
			\journal\OperationLib::update($eOperation, ['thirdParty']);
		}

		// La trace ne porte que les noms déjà en place avant l'appelant, ceux que l'écriture perd vraiment
		$isAssigned = array_fill_keys($operationsAssigned, TRUE);
		$operationsByYear = [];
		$operationsUnnamed = [];
		$namesUnnamed = [];

		foreach($cOperation as $eOperation) {

			if(isset($accounts[$eOperation['accountLabel']]) === FALSE) {
				continue;
			}

			if(isset($isAssigned[$eOperation['id']])) {
				$operationsUnnamed[] = $eOperation['id'];
				$namesUnnamed[$eOperation['id']] = $thirdParties[$eOperation['id']]['name'];
			} else {
				$operationsByYear[$eOperation['financialYear']['id']][] = ['id' => $eOperation['id'], 'thirdParty' => $thirdParties[$eOperation['id']]['id']];
			}

		}

		foreach($operationsByYear as $financialYearId => $operations) {
			\securing\LogLib::createByValues(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_THIRD_PARTY, [
				'financialYear' => $cFinancialYear[$financialYearId],
				'operations' => $operations,
			]);
		}

		if($operationsUnnamed !== []) {
			$out('Règlement(s) sans facture à leur nom, laissé(s) sans tiers : '.count($operationsUnnamed).' écriture(s) : #'.implode(', #', $operationsUnnamed));

			// Exercice par exercice : un règlement reporté a une écriture dans chacun, et leur somme n'est le solde d'aucun
			foreach($cFinancialYear as $eFinancialYear) {
				$cOperationUnnamed = $cOperation->find(fn($eOperation) => (isset($namesUnnamed[$eOperation['id']]) and $eOperation['financialYear']->is($eFinancialYear)));
				self::describeUnnamedBalances($cOperationUnnamed, $namesUnnamed, $out, ' de l\'exercice '.$eFinancialYear->getLabel());
			}

		}

		$accountsUncarried = self::stripUncarriedThirdParties($cFinancialYear, $out, $operationsAssigned);

		// Un règlement qui vient de perdre son nom n'a plus rien à trancher
		if($accountsUncarried !== []) {
			$unresolved = array_values(array_filter($unresolved, fn(array $settlement) => \journal\Operation::model()
				->whereFinancialYear($cFinancialYearImported->last())
				->whereAccountLabel($settlement[0])
				->whereThirdParty($settlement[1])
				->exists()));
		}

		$opposedInitial ??= $opposedBefore;
		$opposedFinal = self::getOpposedAmounts($cFinancialYear);

		$format = fn(float $amount) => number_format($amount, 2, ',', ' ');
		$amountsBefore = 0.0;
		$amountsAfter = 0.0;

		foreach($cFinancialYear as $eFinancialYear) {

			$isImported = $cFinancialYearImported->offsetExists($eFinancialYear['id']);
			$amountsInitial = $opposedInitial[$eFinancialYear['id']];
			$amountsFinal = $opposedFinal[$eFinancialYear['id']];

			foreach(array_keys($amountsInitial + $amountsFinal) as $accountLabel) {

				$amountBefore = $amountsInitial[$accountLabel] ?? 0.0;
				$amountAfter = $amountsFinal[$accountLabel] ?? 0.0;

				// Un exercice qu'aucun FEC n'a rempli reprend à son ouverture les tiers de la clôture d'avant : son bilan peut changer
				if($isImported) {
					$amountsBefore += $amountBefore;
					$amountsAfter += $amountAfter;
				} else if($amountAfter === $amountBefore) {
					continue;
				}

				$hasClosedChange = ($eFinancialYear['status'] === \financialYear\FinancialYear::CLOSE and $amountAfter !== $amountBefore);

				$out('Exercice '.$eFinancialYear->getLabel().($hasClosedChange ? ', clos, dont le bilan change' : '').' : compte '.$accountLabel.', '.$format($amountBefore).' à l\'actif et au passif du bilan, '.$format($amountAfter).' après l\'étape');

			}

		}

		$out('Comptes : '.count($accounts + array_fill_keys($accountsUncarried, TRUE)).' · écritures : '.($cOperation->count() - $cOperationIdle->count() + count($accountsUncarried)).' · à l\'actif et au passif du bilan : '.$format($amountsBefore).' · après l\'étape : '.$format($amountsAfter));

		return $unresolved;

	}

	/**
	 * Le bilan d'ouverture correspond au bilan de clôture de l'exercice précédent (PCG art. 112-2). Quand un compte n'a pas
	 * le même actif et le même passif des deux côtés, les tiers dont le solde diffère perdent sur lui, dans tous les
	 * exercices, le nom que l'étape vient de leur donner ($operationsAssigned) : le bilan d'ouverture ne rend pas leur solde
	 * de clôture. Un tiers écrit d'une autre façon l'année suivante, pour le même montant, ne change
	 * ni l'actif ni le passif, et garde ses deux noms.
	 *
	 * Un compte dont le solde lui-même change d'un bilan à l'autre garde ses noms : l'écart vient du fichier (un collectif
	 * renuméroté, un à-nouveau corrigé), les retirer ne rendrait pas l'égalité, et le compte rendu le nomme.
	 *
	 * Un nom retiré grossit la part sans tiers du compte, que le bilan compense (BalanceSheetLib::offsetImported()) : un
	 * passage jugé égal peut ne plus l'être, d'où les tours. Chaque tour juge tous les passages avant de retirer un nom, sans
	 * quoi le résultat dépendrait de l'ordre des comptes.
	 *
	 * Un à-nouveau sans tiers fait rouvrir au bilan chaque tiers de la clôture sur son solde : ces tiers gardent leur nom,
	 * même absents des à-nouveaux du fichier, où la ligne sans tiers peut les comprendre. Un tiers que seule l'ouverture
	 * nomme n'a pas de solde de clôture, et peut perdre son nom. Le compte rendu donne ces à-nouveaux.
	 *
	 * Un nom déjà en base ne bouge pas : le compte rendu nomme celui qui laisse les deux bilans différents. Seul se juge
	 * le passage d'un exercice clos par son import : la clôture faite dans OTF fige les noms de l'exercice.
	 *
	 * @param int[] $operationsAssigned
	 * @return array<int, string> Le compte de chaque écriture qui perd son nom, par id
	 */
	private static function stripUncarriedThirdParties(\Collection $cFinancialYear, \Closure $out, array $operationsAssigned): array {

		$financialYearsClosedByImport = self::getFinancialYearsClosedByImport();
		$financialYearsOpened = \journal\Operation::model()
			->select('financialYear')
			->whereIsOpening(TRUE)
			->group('financialYear')
			->getColumn('financialYear')
			->getIds();

		// [[exercice clos par son import, exercice suivant qui porte des à-nouveaux]]
		$passages = [];
		$eFinancialYearPrevious = new \financialYear\FinancialYear();

		foreach($cFinancialYear as $eFinancialYear) {

			if(self::isNextFinancialYear($eFinancialYearPrevious, $eFinancialYear) and in_array($eFinancialYearPrevious['id'], $financialYearsClosedByImport) and in_array($eFinancialYear['id'], $financialYearsOpened)) {
				$passages[] = [$eFinancialYearPrevious, $eFinancialYear];
			}

			$eFinancialYearPrevious = $eFinancialYear;

		}

		if($passages === []) {
			return [];
		}

		$details = [];
		$accountsUnnamed = [];

		do {

			[$uncarried, $uneven] = self::getUncarriedThirdParties($passages, $cFinancialYear->last());

			// [compte => [id du tiers => TRUE]]
			$thirdParties = [];

			foreach($uncarried as ['accountLabel' => $accountLabel, 'thirdParty' => $thirdPartyId]) {
				$thirdParties[$accountLabel][$thirdPartyId] = TRUE;
			}

			$cOperation = \journal\Operation::model()
				->select(['id', 'accountLabel', 'thirdParty'])
				->whereId('IN', $operationsAssigned)
				->whereAccountLabel('IN', array_map(strval(...), array_keys($thirdParties)))
				->whereThirdParty('!=', NULL)
				->sort(['id' => SORT_ASC])
				->getCollection()
				->find(fn($eOperation) => isset($thirdParties[$eOperation['accountLabel']][$eOperation['thirdParty']['id']]));

			$hasLost = [];

			foreach($cOperation as $eOperation) {

				$hasLost[$eOperation['accountLabel']][$eOperation['thirdParty']['id']] = TRUE;
				$accountsUnnamed[$eOperation['id']] = $eOperation['accountLabel'];

				// build() ne vérifierait que l'existence du tiers, et il n'y en a plus
				$eOperation['thirdParty'] = new \thirdParty\ThirdParty();
				\journal\OperationLib::update($eOperation, ['thirdParty']);

			}

			$details = [
				...$details,
				...array_filter($uncarried, fn(array $detail) => isset($hasLost[$detail['accountLabel']][$detail['thirdParty']])),
			];

		} while($cOperation->notEmpty());

		$cThirdParty = \thirdParty\ThirdParty::model()
			->select(['id', 'name'])
			->whereId('IN', array_column([...$details, ...$uncarried], 'thirdParty'))
			->getCollection(index: 'id');

		$format = fn(float $amount) => number_format($amount, 2, ',', ' ');
		$describe = fn(array $detail, string $reference = '') => '  '.$cThirdParty[$detail['thirdParty']]['name'].$reference.', compte '.$detail['accountLabel'].', '.$format($detail['closing']).' à la clôture de l\'exercice '.$detail['label'].' et '.$format($detail['opening']).' à l\'ouverture suivante';

		if($accountsUnnamed !== []) {

			ksort($accountsUnnamed);
			$out('Écriture(s) laissée(s) sans tiers, la clôture et l\'ouverture suivante de leur compte différant avec leur nom : '.count($accountsUnnamed).' écriture(s) : #'.implode(', #', array_keys($accountsUnnamed)));

			foreach($details as $detail) {
				$out($describe($detail));
			}

		}

		if($uncarried !== []) {

			$out('Tiers déjà en base dont le nom laisse la clôture et l\'ouverture suivante de leur compte différentes : '.count($uncarried));

			foreach($uncarried as $detail) {
				$out($describe($detail, ' (#'.$detail['thirdParty'].')'));
			}

		}

		if($uneven !== []) {

			$out('Compte(s) dont l\'actif ou le passif diffère entre une clôture et l\'ouverture suivante, à regarder dans les fichiers : '.count($uneven));

			foreach($uneven as ['accountLabel' => $accountLabel, 'label' => $label, 'closing' => $closing, 'opening' => $opening]) {
				$out('  compte '.$accountLabel.', '.$format($closing['debit']).' à l\'actif et '.$format($closing['credit']).' au passif à la clôture de l\'exercice '.$label.', '.$format($opening['debit']).' et '.$format($opening['credit']).' à l\'ouverture suivante');
			}

		}

		self::describeUnnamedOpenings($passages, $cFinancialYear->last(), $out);

		return $accountsUnnamed;

	}

	/**
	 * Les à-nouveaux restés sans tiers, au fichier ou après l'étape, sur les comptes dont la clôture précédente nomme des
	 * tiers.
	 *
	 * @param array<array{\financialYear\FinancialYear, \financialYear\FinancialYear}> $passages
	 */
	private static function describeUnnamedOpenings(array $passages, \financialYear\FinancialYear $eFinancialYearLast, \Closure $out): void {

		$cOperationThirdParty = \overview\BalanceSheetLib::getThirdPartyOperations($eFinancialYearLast);
		$lines = [];

		foreach($passages as [$eFinancialYear, $eFinancialYearNext]) {

			$closing = \overview\BalanceSheetLib::getThirdPartySides($eFinancialYear, FALSE, $cOperationThirdParty);

			$cOperation = \journal\Operation::model()
				->select([
					'accountLabel',
					'balance' => new \Sql('ROUND(SUM(IF(type = "'.\journal\Operation::DEBIT.'", amount, -amount)), 2)', 'float'),
				])
				->whereFinancialYear($eFinancialYearNext)
				->whereIsOpening(TRUE)
				->whereThirdParty(NULL)
				->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
				->group('accountLabel')
				->having('balance != 0')
				->sort(['accountLabel' => SORT_ASC])
				->getCollection();

			foreach($cOperation as $eOperation) {

				if(($closing[$eOperation['accountLabel']]['thirdParties'] ?? []) !== []) {
					$lines[] = '  compte '.$eOperation['accountLabel'].', '.number_format($eOperation['balance'], 2, ',', ' ').' sans tiers à l\'ouverture de l\'exercice '.$eFinancialYearNext->getLabel();
				}

			}

		}

		if($lines !== []) {

			$out('À-nouveau(x) resté(s) sans tiers, sur un compte dont la clôture nomme des tiers : '.count($lines));

			foreach($lines as $line) {
				$out($line);
			}

		}

	}

	private static function isNextFinancialYear(\financialYear\FinancialYear $eFinancialYearPrevious, \financialYear\FinancialYear $eFinancialYear): bool {

		return ($eFinancialYearPrevious->notEmpty() and $eFinancialYear['startDate'] === date('Y-m-d', strtotime($eFinancialYearPrevious['endDate'].' +1 day')));

	}

	/**
	 * Ce que chaque tiers porterait sur son compte de 401, de 404 ou de 411 par ces écritures laissées sans lui.
	 *
	 * @param array<int, ?string> $names Nom du tiers de chaque écriture, par id
	 */
	private static function describeUnnamedBalances(\Collection $cOperation, array $names, \Closure $out, string $suffix = ''): void {

		$balances = [];

		foreach($cOperation as $eOperation) {

			if(self::isThirdPartyDebtAccount($eOperation['accountLabel']) === FALSE) {
				continue;
			}

			$name = $names[$eOperation['id']];
			$amount = $eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount'];

			$balances[$eOperation['accountLabel']][$name] = round(($balances[$eOperation['accountLabel']][$name] ?? 0.0) + $amount, 2);

		}

		ksort($balances, SORT_STRING);

		foreach($balances as $accountLabel => $balancesByName) {

			ksort($balancesByName, SORT_STRING);

			foreach($balancesByName as $name => $balance) {
				$out('  '.$name.', compte '.$accountLabel.', '.number_format($balance, 2, ',', ' ').' sur ces écritures'.$suffix);
			}

		}

	}

	/**
	 * Les tiers dont le solde de clôture et l'à-nouveau diffèrent, sur chaque compte de 401, de 404 et de 411 qui n'a pas
	 * le même actif et le même passif des deux côtés d'un passage, puis les comptes dont l'écart ne vient d'aucun tiers :
	 * leur solde lui-même diffère, ou seule la part sans tiers s'y compense autrement.
	 *
	 * @param array<array{\financialYear\FinancialYear, \financialYear\FinancialYear}> $passages
	 * @return array{array<array{accountLabel: string, thirdParty: int, label: string, closing: float, opening: float}>, array<array{accountLabel: string, label: string, closing: array, opening: array}>}
	 */
	private static function getUncarriedThirdParties(array $passages, \financialYear\FinancialYear $eFinancialYearLast): array {

		$cOperationThirdParty = \overview\BalanceSheetLib::getThirdPartyOperations($eFinancialYearLast);
		$uncarried = [];
		$uneven = [];

		foreach($passages as [$eFinancialYear, $eFinancialYearNext]) {

			$closing = \overview\BalanceSheetLib::getThirdPartySides($eFinancialYear, FALSE, $cOperationThirdParty);
			$opening = \overview\BalanceSheetLib::getThirdPartySides($eFinancialYearNext, TRUE, $cOperationThirdParty);
			$absent = ['debit' => 0.0, 'credit' => 0.0, 'thirdParties' => []];

			foreach(array_keys($closing + $opening) as $accountLabel) {

				$sidesClosing = $closing[$accountLabel] ?? $absent;
				$sidesOpening = $opening[$accountLabel] ?? $absent;

				if($sidesClosing['debit'] === $sidesOpening['debit'] and $sidesClosing['credit'] === $sidesOpening['credit']) {
					continue;
				}

				if(round($sidesClosing['debit'] - $sidesClosing['credit'], 2) !== round($sidesOpening['debit'] - $sidesOpening['credit'], 2)) {
					$uneven[] = ['accountLabel' => (string)$accountLabel, 'label' => $eFinancialYear->getLabel(), 'closing' => $sidesClosing, 'opening' => $sidesOpening];
					continue;
				}

				$hasUncarried = FALSE;

				foreach(array_keys($sidesClosing['thirdParties'] + $sidesOpening['thirdParties']) as $thirdPartyId) {

					$amountClosing = $sidesClosing['thirdParties'][$thirdPartyId] ?? 0.0;
					$amountOpening = $sidesOpening['thirdParties'][$thirdPartyId] ?? 0.0;

					if($amountClosing !== $amountOpening) {
						$hasUncarried = TRUE;
						$uncarried[] = [
							'accountLabel' => (string)$accountLabel,
							'thirdParty' => $thirdPartyId,
							'label' => $eFinancialYear->getLabel(),
							'closing' => $amountClosing,
							'opening' => $amountOpening,
						];
					}

				}

				// La part sans tiers se compense d'un seul côté quand un seul des deux fichiers a un compte auxiliaire
				if($hasUncarried === FALSE) {
					$uneven[] = ['accountLabel' => (string)$accountLabel, 'label' => $eFinancialYear->getLabel(), 'closing' => $sidesClosing, 'opening' => $sidesOpening];
				}

			}

		}

		return [$uncarried, $uneven];

	}

	/** Seuls les exercices remplis par un import FEC portent ce que la reprise a écrit. */
	private static function getFinancialYearsImported(\Collection $cFinancialYear): \Collection {

		$financialYears = \financialYear\Import::model()
			->select('financialYear')
			->whereStatus(\financialYear\Import::DONE)
			->getColumn('financialYear')
			->getIds();

		return $cFinancialYear->find(fn($eFinancialYear) => in_array($eFinancialYear['id'], $financialYears));

	}

	/**
	 * Garde au journal des événements les noms que step=tiers a posés, une trace par exercice et par origine du nom.
	 * S'appelle après stripSettlementThirdParties() : un nom posé puis retiré par la même étape n'a jamais été en base.
	 *
	 * @param int[] $operations
	 * @param array<int, array{label: string, isVerbatim: bool}> $sources Ce que le fichier dit du tiers de chaque écriture
	 * @return int Le nombre d'écritures gardées
	 */
	private static function logRestoredThirdParties(\Collection $cFinancialYear, array $operations, array $sources): int {

		$cOperation = \journal\Operation::model()
			->select(['id', 'financialYear', 'thirdParty' => ['name']])
			->whereId('IN', $operations)
			->whereThirdParty('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		// [exercice => [écrit tel quel au fichier => [« libellé|tiers » => ['label', 'thirdParty', 'operations' => ids]]]]
		$names = [];

		foreach($cOperation as $eOperation) {

			['label' => $label, 'isVerbatim' => $isVerbatim] = $sources[$eOperation['id']];

			$financialYearId = $eOperation['financialYear']['id'];
			$key = $label.'|'.$eOperation['thirdParty']['id'];

			$names[$financialYearId][(int)$isVerbatim][$key] ??= ['label' => $label, 'thirdParty' => $eOperation['thirdParty'], 'operations' => []];
			$names[$financialYearId][(int)$isVerbatim][$key]['operations'][] = $eOperation['id'];

		}

		foreach($names as $financialYearId => $namesByOrigin) {

			foreach($namesByOrigin as $isVerbatim => $namesByKey) {
				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_THIRD_PARTY_RESTORE, [
					'financialYear' => $cFinancialYear[$financialYearId],
					'isVerbatim' => (bool)$isVerbatim,
					'names' => array_values($namesByKey),
				]);
			}

		}

		return $cOperation->count();

	}

	/**
	 * Ce que les tiers de sens contraire d'un même compte portent à la fois à l'actif et au passif du bilan de
	 * clôture : [exercice => [compte => montant]]. Les soldes sont ceux du bilan, reportés d'un exercice à l'autre.
	 */
	private static function getOpposedAmounts(\Collection $cFinancialYear): array {

		$opposed = [];

		foreach($cFinancialYear as $eFinancialYear) {

			$debits = [];
			$credits = [];

			foreach(\overview\BalanceSheetLib::getSupplierCustomerBalances($eFinancialYear) as $eOperation) {

				$accountLabel = $eOperation['accountLabel'];

				if(self::isThirdPartyDebtAccount($accountLabel) === FALSE) {
					continue;
				}

				$debits[$accountLabel] = ($debits[$accountLabel] ?? 0.0) + max(0.0, $eOperation['amount']);
				$credits[$accountLabel] = ($credits[$accountLabel] ?? 0.0) + max(0.0, -$eOperation['amount']);

			}

			$opposed[$eFinancialYear['id']] = [];

			foreach($debits as $accountLabel => $amountDebit) {

				$amount = round(min($amountDebit, $credits[$accountLabel]), 2);

				if($amount > 0.0) {
					$opposed[$eFinancialYear['id']][$accountLabel] = $amount;
				}

			}

		}

		return $opposed;

	}

	/**
	 * Les tiers réglés au-delà de leurs factures sur un compte où des tiers de sens contraire restent au bilan
	 * ($opposed, getOpposedAmounts()) : [compte => [id du tiers => id du tiers]]. Un fournisseur y est débiteur,
	 * un client créditeur. Un tiers soldé n'y figure pas, son nom ne porte rien au bilan.
	 */
	private static function getOverpaidThirdParties(\Collection $cFinancialYear, array $opposed): array {

		$thirdParties = [];

		foreach($cFinancialYear as $eFinancialYear) {

			if($opposed[$eFinancialYear['id']] === []) {
				continue;
			}

			foreach(\overview\BalanceSheetLib::getSupplierCustomerBalances($eFinancialYear, isNamed: TRUE) as $eOperation) {

				$accountLabel = $eOperation['accountLabel'];
				$isCustomer = str_starts_with($accountLabel, (string)\account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS);

				if(
					isset($opposed[$eFinancialYear['id']][$accountLabel]) and
					$eOperation['thirdParty']->notEmpty() and
					($isCustomer ? $eOperation['amount'] < 0.0 : $eOperation['amount'] > 0.0)
				) {
					$thirdParties[$accountLabel][$eOperation['thirdParty']['id']] = $eOperation['thirdParty']['id'];
				}

			}

		}

		return $thirdParties;

	}

	/**
	 * Les écritures dont le tiers se retire, parmi celles des tiers donnés ([compte => [id du tiers => id]]) : celles
	 * des tiers qui n'ont que des règlements sur le compte (stripSettlementThirdParties()). Rend aussi les
	 * règlements à trancher.
	 *
	 * @return array{\Collection, array<array{string, int, float}>}
	 */
	private static function getSettlementOperations(\Collection $cFinancialYear, array $financialYearsImported, array $thirdParties, array $advances, array $operationsAssigned): array {

		if($thirdParties === []) {
			return [new \Collection(), []];
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'accountLabel', 'thirdParty' => ['name', 'supplierAccountNumber', 'customerAccountNumber'], 'type', 'amount', 'hash', 'isOpening', 'number', 'financialYear'])
			->whereAccountLabel('IN', array_map(strval(...), array_keys($thirdParties)))
			->whereThirdParty('IN', array_unique(array_merge(...array_values($thirdParties))))
			->sort(['id' => SORT_ASC])
			->getCollection()
			->find(fn($eOperation) => isset($thirdParties[$eOperation['accountLabel']][$eOperation['thirdParty']['id']]));

		// [hash => TRUE] des écritures qui passent par la trésorerie, et de celles qui portent un compte étranger à un
		// règlement. Un règlement constate aussi la TVA, exigible à l'encaissement (article 298 bis du CGI), et
		// l'exploitant ou un associé peut en payer une part.
		$hashes = array_unique($cOperation->getColumn('hash'));
		$getHashes = fn(string $condition) => array_fill_keys(\journal\Operation::model()
			->select('hash')
			->whereHash('IN', $hashes)
			->where(new \Sql($condition))
			->getColumn('hash'), TRUE);

		$settlements = $getHashes(\journal\ThirdPartyBalanceLib::getClassesCondition([\account\AccountSetting::FINANCIAL_GENERAL_CLASS]));
		$others = $getHashes('NOT '.\journal\ThirdPartyBalanceLib::getClassesCondition([
			\account\AccountSetting::FINANCIAL_GENERAL_CLASS,
			\account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_CLASS,
			\account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS,
			\account\AccountSetting::VAT_CLASS,
			\account\AccountSetting::OWNER_S_ACCOUNT_CLASS,
			\account\AccountSetting::ASSOCIATE_ACCOUNT_CLASS,
		]));

		$financialYearsWithoutCode = \financialYear\ImportLib::getFinancialYearsWithoutThirdPartyCode($cFinancialYear);
		$financialYearLast = array_last(array_intersect($cFinancialYear->getIds(), $financialYearsImported));

		// [exercice => id de l'exercice d'avant, NULL s'il n'est pas repris]
		$financialYearsPrevious = [];
		$eFinancialYearPrevious = new \financialYear\FinancialYear();

		foreach($cFinancialYear as $eFinancialYear) {
			$hasPrevious = (self::isNextFinancialYear($eFinancialYearPrevious, $eFinancialYear) and in_array($eFinancialYearPrevious['id'], $financialYearsImported));
			$financialYearsPrevious[$eFinancialYear['id']] = $hasPrevious ? $eFinancialYearPrevious['id'] : NULL;
			$eFinancialYearPrevious = $eFinancialYear;
		}

		$isImport = fn(\journal\Operation $eOperation) => str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT);
		$getSign = fn(\journal\Operation $eOperation) => $eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1;
		$isInvoiceSide = fn(\journal\Operation $eOperation) => ($eOperation['type'] === \journal\Operation::DEBIT) === str_starts_with($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_CUSTOMER_CLASS);

		// [exercice => [« compte|tiers » => solde de clôture]] des exercices dont le suivant porte un à-nouveau à juger
		$balances = [];

		// [exercice => [« compte|tiers » => TRUE]] où le tiers a une écriture
		$present = [];

		// [exercice => [« compte|tiers » => somme de ses à-nouveaux du FEC]] : le cabinet peut reporter un solde en
		// plusieurs lignes
		$openings = [];

		foreach($cOperation as $eOperation) {

			$key = $eOperation['accountLabel'].'|'.$eOperation['thirdParty']['id'];
			$present[$eOperation['financialYear']['id']][$key] = TRUE;

			if($eOperation['isOpening'] and $isImport($eOperation)) {
				$openings[$eOperation['financialYear']['id']][$key] = ($openings[$eOperation['financialYear']['id']][$key] ?? 0.0) + $eOperation['amount'] * $getSign($eOperation);
			}

			$financialYearPrevious = $financialYearsPrevious[$eOperation['financialYear']['id']];

			if($financialYearPrevious === NULL or isset($balances[$financialYearPrevious]) or $eOperation['isOpening'] === FALSE or $isImport($eOperation) === FALSE or $isInvoiceSide($eOperation) === FALSE) {
				continue;
			}

			$balances[$financialYearPrevious] = [];

			foreach(\overview\BalanceSheetLib::getThirdPartySides($cFinancialYear[$financialYearPrevious], FALSE) as $accountLabel => ['thirdParties' => $amounts]) {

				foreach($amounts as $thirdPartyId => $amount) {
					$balances[$financialYearPrevious][$accountLabel.'|'.$thirdPartyId] = $amount;
				}

			}

		}

		$isAssigned = array_fill_keys($operationsAssigned, TRUE);
		$financialYearsClosedByImport = self::getFinancialYearsClosedByImport();

		// Les à-nouveaux du tiers n'ajoutent rien, dans le sens de la ligne, au solde de même sens de la clôture d'avant. Un
		// tiers que le compte ne connaît pas l'année d'avant n'a rien à reconduire : chacune de ses lignes compte.
		$isCarried = function(\journal\Operation $eOperation, int $financialYearPrevious) use($openings, $balances, $present, $getSign): bool {

			$key = $eOperation['accountLabel'].'|'.$eOperation['thirdParty']['id'];
			$balance = $balances[$financialYearPrevious][$key] ?? 0.0;

			if(isset($present[$financialYearPrevious][$key]) === FALSE and $balance === 0.0) {
				return FALSE;
			}

			return round($openings[$eOperation['financialYear']['id']][$key] * $getSign($eOperation) - max(0.0, $balance * $getSign($eOperation)), 2) <= 0.0;

		};

		// Clés « compte|tiers »
		$kept = [];
		$settled = [];
		$latest = [];

		foreach($cOperation as $eOperation) {

			$key = $eOperation['accountLabel'].'|'.$eOperation['thirdParty']['id'];
			$financialYearId = $eOperation['financialYear']['id'];

			if(
				in_array($eOperation['thirdParty']['id'], $advances, TRUE) or
				$eOperation['thirdParty']['supplierAccountNumber'] !== NULL or
				$eOperation['thirdParty']['customerAccountNumber'] !== NULL or
				(isset($isAssigned[$eOperation['id']]) === FALSE and self::isRepriseOperation($eOperation, $cFinancialYear[$financialYearId], in_array($financialYearId, $financialYearsClosedByImport)) === FALSE) or
				($isImport($eOperation) and in_array($financialYearId, $financialYearsWithoutCode) === FALSE)
			) {
				$kept[$key] = TRUE;
				continue;
			}

			if($eOperation['isOpening']) {

				$financialYearPrevious = $financialYearsPrevious[$financialYearId];

				if($isImport($eOperation) and (
					$financialYearPrevious === NULL or
					($isInvoiceSide($eOperation) and $isCarried($eOperation, $financialYearPrevious) === FALSE)
				)) {
					$kept[$key] = TRUE;
				}

				continue;

			}

			if(isset($others[$eOperation['hash']]) or isset($settlements[$eOperation['hash']]) === FALSE) {
				$kept[$key] = TRUE;
				continue;
			}

			$settled[$key] = TRUE;

			if($financialYearId === $financialYearLast) {
				$latest[$key] = ($latest[$key] ?? 0.0) + $eOperation['amount'] * $getSign($eOperation);
			}

		}

		$unresolved = [];

		foreach(array_diff_key($latest, $kept) as $key => $amount) {
			[$accountLabel, $thirdPartyId] = explode('|', $key);
			$unresolved[] = [$accountLabel, (int)$thirdPartyId, abs(round($amount, 2))];
		}

		$settled = array_diff_key($settled, $kept, $latest);

		return [$cOperation->find(fn($eOperation) => isset($settled[$eOperation['accountLabel'].'|'.$eOperation['thirdParty']['id']])), $unresolved];

	}

	/**
	 * L'écriture vient de la reprise et peut encore changer de tiers : une ligne d'un FEC, ou l'à-nouveau que
	 * l'ouverture en a tiré.
	 */
	private static function isRepriseOperation(\journal\Operation $eOperation, \financialYear\FinancialYear $eFinancialYear, bool $isClosedByImport): bool {

		if(
			str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_FEC_IMPORT) === FALSE and
			($eOperation['isOpening'] and str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED)) === FALSE
		) {
			return FALSE;
		}

		return self::isFrozen($eOperation, $eFinancialYear, $isClosedByImport) === FALSE;

	}

	/**
	 * L'écriture ne se modifie plus : validée dans un exercice ouvert (PCG art. 1031-3), ou figée par la clôture faite
	 * dans OTF (PCG art. 1031-4), que l'exercice ait été importé ou non.
	 */
	private static function isFrozen(\journal\Operation $eOperation, \financialYear\FinancialYear $eFinancialYear, bool $isClosedByImport): bool {

		return ($eFinancialYear['status'] === \financialYear\FinancialYear::OPEN) ? $eOperation['number'] !== NULL : $isClosedByImport === FALSE;

	}

	/**
	 * Les exercices que l'import de leur fichier a clos lui-même. Un exercice rouvert puis clos dans OTF après cet
	 * import n'en est plus : sa clôture est celle de la structure. Une clôture dont la trace ne nomme pas l'exercice
	 * peut être celle de n'importe lequel : aucun de ceux importés avant elle ne compte alors comme clos par son import.
	 *
	 * @return int[]
	 */
	private static function getFinancialYearsClosedByImport(): array {

		$importedAt = [];

		foreach(\financialYear\Import::model()
			->select(['id', 'financialYear', 'createdAt'])
			->whereStatus(\financialYear\Import::DONE)
			->whereFinancialYearStatus(\financialYear\Import::CLOSED)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eImport) {
			$importedAt[$eImport['financialYear']['id']] = $eImport['createdAt'];
		}

		foreach(\securing\Log::model()
			->select(['id', 'data', 'doneAt'])
			->whereEvent('IN', [\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE])
			->getCollection() as $eLog) {

			$financialYearId = $eLog['data']['financialYear']['id'] ?? NULL;

			$importedAt = array_filter(
				$importedAt,
				fn(string $createdAt, int $id) => ($financialYearId !== NULL and $financialYearId !== $id) or $eLog['doneAt'] <= $createdAt,
				ARRAY_FILTER_USE_BOTH
			);

		}

		return array_keys($importedAt);

	}

	/**
	 * Tient les écritures que step=tiers va nommer, leurs exercices, et les tiers existants qu'elles vont recevoir : ce
	 * qu'elles peuvent recevoir a été jugé sur l'état lu avant la transaction, que la structure a pu changer depuis.
	 */
	private static function lockUnnamedOperations(\Collection $cFinancialYear, \Collection $cOperation, \Collection $cThirdParty): void {

		$cFinancialYearLocked = \financialYear\FinancialYear::model()
			->select(['id', 'status'])
			->whereId('IN', $cFinancialYear->getIds())
			->option('for-update')
			->getCollection(index: 'id');

		$cOperationLocked = \journal\Operation::model()
			->select(['id', 'number', 'thirdParty'])
			->whereId('IN', $cOperation->getIds())
			->option('for-update')
			->getCollection(index: 'id');

		$cThirdPartyLocked = \thirdParty\ThirdParty::model()
			->select(['id', 'name'])
			->whereId('IN', $cThirdParty->getIds())
			->option('for-update')
			->getCollection(index: 'id');

		$hasChanged = (
			$cThirdParty->contains(fn($eThirdParty) => $cThirdPartyLocked->offsetExists($eThirdParty['id']) === FALSE or $cThirdPartyLocked[$eThirdParty['id']]['name'] !== $eThirdParty['name']) or
			$cFinancialYear->contains(fn($eFinancialYear) => $cFinancialYearLocked->offsetExists($eFinancialYear['id']) === FALSE or $cFinancialYearLocked[$eFinancialYear['id']]['status'] !== $eFinancialYear['status']) or
			$cOperation->contains(fn($eOperation) => (
				$cOperationLocked->offsetExists($eOperation['id']) === FALSE or
				$cOperationLocked[$eOperation['id']]['number'] !== $eOperation['number'] or
				$cOperationLocked[$eOperation['id']]['thirdParty']->notEmpty()
			))
		);

		if($hasChanged) {
			\journal\Operation::model()->rollBack();
			throw new \Exception('Une écriture, un exercice ou un tiers a changé pendant l\'étape, à relancer : rien n\'est écrit.');
		}

	}

	/**
	 * Un nom sans sa casse, ses accents, sa ponctuation ni ses espaces : deux noms égaux ici sont le même, écrit
	 * autrement. ThirdPartyLib::getNameKey() rapproche davantage, sans les nombres ni les mots courts.
	 */
	private static function getNameCharacters(string $name): string {

		$characters = preg_replace('/[^a-z0-9]+/', '', iconv('UTF-8', 'ASCII//TRANSLIT', mb_strtolower($name, 'UTF-8')));

		return ($characters === '') ? mb_strtolower($name, 'UTF-8') : $characters;

	}

	/**
	 * Avant la garde anti-doublon d'ImportLib::create() (ce4f67c38, 31/08/2026), rien n'empêchait
	 * de déposer deux fois le même fichier sur le même exercice : une structure l'a fait le 04/08/2026,
	 * sept minutes d'écart, et porte chacune des 250 écritures en double.
	 *
	 * Les écritures d'un import fait avant do322 ne désignent pas l'import qui les a écrites, et c'est
	 * le cas des doublons de cette structure ; depuis, journal\Operation.import le dit. treatImport() les insère toutes
	 * dans une transaction et pose createdAt = NOW(), puis marque l'import terminé dans le même
	 * geste : elles naissent donc entre la création de l'import et sa dernière mise à jour. Pour
	 * que la fenêtre ne puisse pas se tromper d'import, on exige que les écritures de l'import
	 * retiré soient, ligne pour ligne, celles de l'import gardé.
	 */
	public static function duplicate(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$eImport = self::getImportDone($arguments);

		$eFinancialYear = $eImport['financialYear'];

		// Le contenu se compare une fois chargé des deux côtés : la lecture perd le saut de ligne final
		// que la base conserve, donc un whereContent() sur la valeur lue ne trouve pas même sa ligne.
		$eImportKept = \financialYear\Import::model()
			->select(['id', 'filename', 'content', 'createdAt', 'updatedAt'])
			->whereFinancialYear($eFinancialYear)
			->whereStatus(\financialYear\Import::DONE)
			->whereId('<', $eImport['id'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->find(fn($e) => $e['content'] === $eImport['content'], limit: 1, default: new \financialYear\Import());

		if($eImportKept->empty()) {
			throw new \Exception('Aucun import terminé plus ancien ne porte le même fichier sur l\'exercice #'.$eFinancialYear['id'].' : l\'import #'.$eImport['id'].' n\'est pas un doublon.');
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out('  import gardé   #'.$eImportKept['id'].' '.$eImportKept['filename'].' du '.$eImportKept['createdAt']);
		$out('  import retiré  #'.$eImport['id'].' '.$eImport['filename'].' du '.$eImport['createdAt']);
		$out(str_repeat('=', 78));

		$cOperationKept = self::getImportOperations($eImport, $eImportKept);
		$cOperation = self::getImportOperations($eImport, $eImport);

		$key = fn(\journal\Operation $e) => implode('|', [
			$e['date'], $e['journalCode']['id'] ?? '', $e['accountNumber'], $e['accountLabel'],
			$e['description'], $e['document'] ?? '', $e['type'], $e['amount'], (int)$e['isOpening'],
		]);

		$keysKept = $cOperationKept->makeArray($key);
		$keys = $cOperation->makeArray($key);
		sort($keysKept);
		sort($keys);

		$lines = count(\financialYear\ImportLib::getContentLines($eImport['content'])) - 1;

		$out('  lignes du fichier     '.$lines);
		$out('  écritures de #'.$eImportKept['id'].'      '.$cOperationKept->count());
		$out('  écritures de #'.$eImport['id'].'      '.$cOperation->count());

		if($cOperation->empty() or $keys !== $keysKept) {
			throw new \Exception('Les écritures de l\'import #'.$eImport['id'].' ne sont pas, ligne pour ligne, celles de l\'import #'.$eImportKept['id'].' : rien n\'est retiré.');
		}

		self::removeImport($eImport, $cOperation, $write, $out);

	}

	/**
	 * Avant que treatImport() refuse un import terminé (da47545a5, 26/09/2026), un import remis en
	 * file après son traitement était réécrit en entier : une structure porte ainsi deux fois les 858 lignes
	 * de son exercice 2025, écrites par le même import à 15:46 puis à 15:51 le 20/05/2026. Il n'y a
	 * qu'un import, donc duplicate() ne s'applique pas, et il reste terminé : seules les écritures des
	 * passages suivants partent.
	 *
	 * Un passage écrit toutes ses lignes dans une transaction, sous des hash qu'il tire lui-même : les
	 * écritures de l'import, prises dans l'ordre de leurs id, se découpent donc en passages de la taille
	 * du fichier. Chaque passage doit être, ligne pour ligne, le fichier de l'import, et ses groupes ne
	 * doivent appartenir qu'à lui ; sinon rien n'est retiré.
	 */
	public static function replay(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$eImport = self::getImportDone($arguments);

		$eFinancialYear = $eImport['financialYear'];

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out('  import #'.$eImport['id'].' du '.$eImport['createdAt'].', terminé le '.$eImport['updatedAt']);
		$out(str_repeat('=', 78));

		// Les écritures se rattachent à l'import par leur date de création : un autre import terminé
		// du même exercice dont le traitement croise cette fenêtre y mêlerait les siennes.
		$nImportCrossing = \financialYear\Import::model()
			->whereFinancialYear($eFinancialYear)
			->whereStatus(\financialYear\Import::DONE)
			->whereId('!=', $eImport['id'])
			->whereCreatedAt('<=', $eImport['updatedAt'])
			->whereUpdatedAt('>=', $eImport['createdAt'])
			->count();

		if($nImportCrossing > 0) {
			throw new \Exception($nImportCrossing.' autre(s) import(s) terminé(s) de l\'exercice #'.$eFinancialYear['id'].' croisent l\'import #'.$eImport['id'].' : ses passages ne se séparent pas des leurs.');
		}

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'date', 'accountLabel', 'type', 'amount', 'lettering'])
			->whereFinancialYear($eFinancialYear)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereCreatedAt('>=', $eImport['createdAt'])
			->whereCreatedAt('<=', $eImport['updatedAt'])
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		$keysFile = self::getFecKeys($eImport, $eFinancialYear);
		sort($keysFile);

		$lines = count($keysFile);

		$out('  lignes du fichier     '.$lines);
		$out('  écritures de l\'import '.$cOperation->count());

		if($lines === 0 or $cOperation->count() % $lines !== 0) {
			throw new \Exception('Les écritures de l\'import #'.$eImport['id'].' ne font pas un nombre entier de passages de '.$lines.' lignes : rien n\'est retiré.');
		}

		$runs = intdiv($cOperation->count(), $lines);

		$out('  passages              '.$runs);

		if($runs === 1) {
			$out('L\'import #'.$eImport['id'].' n\'a été écrit qu\'une fois : rien à retirer.');
			return;
		}

		$passages = array_fill(0, $runs, ['keys' => [], 'hashes' => []]);
		$cOperationRemoved = new \Collection();
		$position = 0;

		foreach($cOperation as $eOperation) {

			$run = intdiv($position++, $lines);

			$passages[$run]['keys'][] = implode('|', [
				$eOperation['date'], $eOperation['accountLabel'], number_format($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount'], 2, '.', ''),
			]);
			$passages[$run]['hashes'][$eOperation['hash']] = TRUE;

			if($run > 0) {
				$cOperationRemoved[$eOperation['id']] = $eOperation;
			}

		}

		$hashesSeen = [];

		foreach($passages as $run => $passage) {

			sort($passage['keys']);

			if($passage['keys'] !== $keysFile) {
				throw new \Exception('Le passage '.($run + 1).' de l\'import #'.$eImport['id'].' n\'est pas, ligne pour ligne, son fichier : rien n\'est retiré.');
			}

			if(array_intersect_key($passage['hashes'], $hashesSeen) !== []) {
				throw new \Exception('Le passage '.($run + 1).' de l\'import #'.$eImport['id'].' partage un groupe avec un passage précédent : rien n\'est retiré.');
			}

			$hashesSeen += $passage['hashes'];

		}

		// Un exercice clos par l'import lui-même (statut demandé au dépôt) n'a rien arrêté que ces
		// lignes. Des à-nouveaux écrits depuis sur l'exercice suivant ont été calculés sur le double :
		// les retirer seul les laisserait faux, la question revient alors à la structure.
		if($eFinancialYear->acceptAdd() === FALSE) {

			if($eImport['financialYearStatus'] !== \financialYear\Import::CLOSED) {
				throw new \Exception('L\'exercice #'.$eFinancialYear['id'].' a été clos après l\'import : retirer ses écritures changerait des comptes arrêtés, la question revient à la structure.');
			}

			$cFinancialYearNext = FinancialYear::model()
				->select(['id'])
				->whereStartDate('>', $eFinancialYear['endDate'])
				->getCollection();

			$nOpening = $cFinancialYearNext->empty() ? 0 : \journal\Operation::model()
				->whereFinancialYear('IN', $cFinancialYearNext)
				->whereIsOpening(TRUE)
				->count();

			if($nOpening > 0) {
				throw new \Exception($nOpening.' écriture(s) d\'à-nouveau sur les exercices suivants ont été calculées sur le double : rien n\'est retiré, la question revient à la structure.');
			}

			$out('  exercice clos par l\'import, aucun à-nouveau écrit depuis sur les exercices suivants');

		}

		self::assertDetachable($eImport, $cOperationRemoved, $out);

		$out('  écritures à retirer   '.$cOperationRemoved->count().', passages 2 à '.$runs);

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour retirer les écritures en double de l\'import #'.$eImport['id'].'.');
			return;
		}

		\journal\Operation::model()->beginTransaction();

			\journal\OperationLib::deleteImported($cOperationRemoved);

			\financialYear\FinancialYearLib::recalculateHasOpeningBalance(\financialYear\FinancialYearLib::getById($eFinancialYear['id']));

			DocumentLib::cleanBilanCache($eFinancialYear);

		\journal\Operation::model()->commit();

		\financialYear\FinancialYearLib::deleteCache($eStructure);

		$out($cOperationRemoved->count().' écritures en double retirées, l\'import #'.$eImport['id'].' reste terminé.');

	}

	/**
	 * Une structure importe parfois elle-même le FEC que la reprise doit remplacer. Cogilog numérote
	 * toutes ses écritures 0, et treatImport() fait alors de chaque journal une seule écriture
	 * (une structure, 12/10/2026 : six écritures pour 2 263 lignes), sans à-nouveau, dans un exercice dont la
	 * tenue ne se change plus dès qu'il porte une écriture.
	 *
	 * On ne retire que ce que la reprise réécrit : le fichier qui remplace l'import (fec=) doit porter
	 * les mêmes lignes. Chaque écart, ligne de l'import absente du fichier ou ligne du fichier absente
	 * de l'import, s'imprime, et leur nombre se recopie dans ecart= : rien n'est retiré tant qu'il ne
	 * tombe pas juste, la structure ayant pu corriger son fichier entre les deux. Les écritures sont
	 * aussi comparées au contenu de l'import, ligne pour ligne, pour que la fenêtre de dates de
	 * getImportOperations() ne prenne pas une écriture d'un autre import.
	 */
	public static function withdraw(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$path = (string)($arguments['fec'] ?? '');

		if($path === '' or is_readable($path) === FALSE) {
			throw new \Exception('Paramètre requis : fec=<chemin du fichier qui remplace l\'import>');
		}

		$eImport = self::getImportDone($arguments);

		$eFinancialYear = $eImport['financialYear'];

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out('  import retiré  #'.$eImport['id'].' '.$eImport['filename'].' du '.$eImport['createdAt']);
		$out('  remplacé par   '.basename($path));
		$out(str_repeat('=', 78));

		$cOperation = self::getImportOperations($eImport, $eImport);

		$keysOperation = $cOperation->makeArray(fn(\journal\Operation $e) => implode('|', [
			$e['date'], $e['accountLabel'], number_format($e['type'] === \journal\Operation::DEBIT ? $e['amount'] : -$e['amount'], 2, '.', ''),
		]));
		$keysImport = self::getFecKeys($eImport, $eFinancialYear);
		$keysFile = self::getFecKeys(new \financialYear\Import(['content' => file_get_contents($path), 'rules' => $eImport['rules']]), $eFinancialYear);

		sort($keysOperation);
		sort($keysImport);

		$out('  lignes de l\'import    '.count($keysImport));
		$out('  écritures             '.count($keysOperation));
		$out('  lignes du fichier     '.count($keysFile));

		if($cOperation->empty() or $keysOperation !== $keysImport) {
			throw new \Exception('Les écritures de l\'import #'.$eImport['id'].' ne sont pas, ligne pour ligne, celles de son fichier : rien n\'est retiré.');
		}

		$countImport = array_count_values($keysImport);
		$countFile = array_count_values($keysFile);

		$differences = [];

		foreach([['import seul ', $countImport, $countFile], ['fichier seul', $countFile, $countImport]] as [$side, $countFrom, $countTo]) {

			foreach($countFrom as $key => $count) {

				for($missing = $count - ($countTo[$key] ?? 0); $missing > 0; $missing--) {
					$differences[] = '  '.$side.'  '.str_replace('|', '  ', $key);
				}

			}

		}

		foreach($differences as $difference) {
			$out($difference);
		}

		$out('  écarts                '.count($differences));

		if((int)($arguments['ecart'] ?? -1) !== count($differences)) {

			if($write) {
				throw new \Exception('ecart='.count($differences).' est attendu, après lecture de chaque écart ci-dessus : rien n\'est retiré.');
			}

			$out('  ecart='.count($differences).' à poser avec write=1, après lecture de chaque écart ci-dessus');

		}

		self::removeImport($eImport, $cOperation, $write, $out);

	}

	private static function getImportDone(array $arguments): \financialYear\Import {

		$importId = (int)($arguments['import'] ?? 0);

		if($importId === 0) {
			throw new \Exception('Paramètre requis : import=<id de l\'import à retirer>');
		}

		$eImport = \financialYear\Import::model()
			->select(['id', 'status', 'financialYearStatus', 'filename', 'content', 'rules', 'createdAt', 'updatedAt', 'financialYear' => \financialYear\FinancialYear::getSelection()])
			->whereId($importId)
			->get();

		if($eImport->empty() or $eImport['status'] !== \financialYear\Import::DONE) {
			throw new \Exception('L\'import #'.$importId.' n\'existe pas ou n\'est pas terminé.');
		}

		return $eImport;

	}

	/**
	 * Les écritures nées pendant l'import $eImportWindow, sur l'exercice de $eImport.
	 */
	private static function getImportOperations(\financialYear\Import $eImport, \financialYear\Import $eImportWindow): \Collection {

		return \journal\Operation::model()
			->select(['id', 'hash', 'date', 'journalCode', 'accountNumber', 'accountLabel', 'description', 'document', 'type', 'amount', 'isOpening', 'lettering', 'thirdParty'])
			->whereFinancialYear($eImport['financialYear'])
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereCreatedAt('>=', $eImportWindow['createdAt'])
			->whereCreatedAt('<=', $eImportWindow['updatedAt'])
			->getCollection(index: 'id');

	}

	/**
	 * Une clé par ligne d'un FEC, date, compte et montant signé, telle que treatImport() l'écrirait :
	 * même lecture (extractLineElements()), mêmes lignes écartées hors de l'exercice, même compte de
	 * tiers. Le libellé n'en fait pas partie, son encodage changeant d'un export à l'autre.
	 */
	private static function getFecKeys(\financialYear\Import $eImport, FinancialYear $eFinancialYear): array {

		$lines = \financialYear\ImportLib::getContentLines($eImport['content']);
		$header = array_shift($lines);
		$delimiter = \financialYear\ImportLib::extractDelimiter($eImport['content']);
		$headerCols = explode($delimiter, $header);
		$headerModel = \financialYear\ImportLib::extractModel($headerCols);

		$keys = [];

		foreach($lines as $line) {

			$cols = \financialYear\ImportLib::extractLineElements($delimiter, $line, $headerCols, $headerModel);

			$date = \preaccounting\FecLib::toDate($cols[\preaccounting\FecLib::FEC_COLUMN_DATE]);

			if(FinancialYearLib::isDateInFinancialYear($date, $eFinancialYear) === FALSE) {
				continue;
			}

			[, , , , $compteNum, , $compAuxNum] = $cols;
			$debit = (float)str_replace(',', '.', $cols[\preaccounting\FecLib::FEC_COLUMN_DEBIT]);
			$credit = (float)str_replace(',', '.', $cols[\preaccounting\FecLib::FEC_COLUMN_CREDIT]);

			$keys[] = implode('|', [
				$date,
				\financialYear\ImportLib::getThirdPartyAccountNumber($eImport['rules']['tiers'] ?? [], $compteNum, $compAuxNum) ?? $compteNum,
				number_format(round($debit - $credit, 2), 2, '.', ''),
			]);

		}

		return $keys;

	}

	/**
	 * Ce qui s'est accroché aux écritures depuis l'import : les retirer le déferait, et rien ne dit
	 * que la structure ne s'est pas appuyée sur elles. Une déclaration de TVA arrêtée ne bloque pas,
	 * elle se signale.
	 */
	private static function assertDetachable(\financialYear\Import $eImport, \Collection $cOperation, \Closure $out): void {

		$eFinancialYear = $eImport['financialYear'];

		$blockers = [];

		$cOperationCashflow = \journal\OperationCashflow::model()
			->select(['operation', 'cashflow'])
			->whereOperation('IN', $cOperation)
			->getCollection();

		foreach($cOperationCashflow as $eOperationCashflow) {
			$blockers[] = 'écriture #'.$eOperationCashflow['operation']['id'].' rapprochée de l\'opération bancaire #'.$eOperationCashflow['cashflow']['id'];
		}

		$cOperationAsset = \journal\OperationAsset::model()
			->select(['operation', 'asset'])
			->whereOperation('IN', $cOperation)
			->getCollection();

		foreach($cOperationAsset as $eOperationAsset) {
			$blockers[] = 'écriture #'.$eOperationAsset['operation']['id'].' rattachée à la fiche #'.$eOperationAsset['asset']['id'];
		}

		foreach(\journal\DeferralLib::getByOperations($cOperation) as $eDeferral) {
			$blockers[] = 'écriture #'.$eDeferral['operation']['id'].' portant une charge ou un produit constaté d\'avance';
		}

		// Un justificatif suit le groupe par son hash : retirer le groupe le détacherait sans le dire.
		$cProofOperation = \proof\Operation::model()
			->select(['proof', 'hash'])
			->whereHash('IN', array_unique($cOperation->getColumn('hash')))
			->getCollection();

		foreach($cProofOperation as $eProofOperation) {
			$blockers[] = 'groupe '.$eProofOperation['hash'].' portant le justificatif #'.$eProofOperation['proof']['id'];
		}

		// number et validatedAt ne disent rien ici : treatImport() pose les deux sur chaque ligne, le
		// numéro venant de l'EcritureNum du fichier ou de sa renumérotation.
		foreach($cOperation as $eOperation) {

			if($eOperation['lettering'] !== NULL) {
				$blockers[] = 'écriture #'.$eOperation['id'].' lettrée ('.$eOperation['lettering'].')';
			}

		}

		$cOperationLinked = \journal\Operation::model()
			->select(['id', 'operation'])
			->whereOperation('IN', $cOperation)
			->whereId('NOT IN', $cOperation)
			->getCollection();

		foreach($cOperationLinked as $eOperationLinked) {
			$blockers[] = 'écriture #'.$eOperationLinked['id'].', hors de l\'import, liée à l\'écriture #'.$eOperationLinked['operation']['id'];
		}

		if($blockers !== []) {
			foreach($blockers as $blocker) {
				$out('  ! '.$blocker);
			}
			throw new \Exception(count($blockers).' écriture(s) de l\'import #'.$eImport['id'].' portent un rattachement : rien n\'est retiré.');
		}

		// Une déclaration de TVA arrêtée a pu compter ces écritures : on ne la touche pas, elle a été
		// déposée telle quelle, mais la structure doit le savoir.
		$cDeclaration = \vat\Declaration::model()
			->select(['id', 'from', 'to', 'status'])
			->whereFinancialYear($eFinancialYear)
			->whereStatus('!=', \vat\Declaration::DRAFT)
			->getCollection();

		foreach($cDeclaration as $eDeclaration) {
			$out('  déclaration de TVA #'.$eDeclaration['id'].' du '.$eDeclaration['from'].' au '.$eDeclaration['to'].' · '.$eDeclaration['status'].' : à relire avec la structure');
		}

	}

	/**
	 * Supprime un exercice ouvert et tout ce qu'il porte, pour une structure qui recommence la comptabilité de cet
	 * exercice (décidé le 2026-12-09). Les écritures validées ne s'effacent que si toutes viennent d'un FEC importé, qui
	 * les a recopiées validées du logiciel d'origine : une copie importée n'est pas un enregistrement du livre-journal
	 * de OTF (règle retenue pour la réinitialisation, `company\ResetLib::fillRefusals()`), alors qu'une écriture que OTF a
	 * validée reste intangible (PCG, art. 1031-3).
	 *
	 * Rien ne s'efface tant qu'une raison tient : un exercice clos par OTF ou suivi d'un autre, un import en cours, une écriture
	 * validée par OTF, une trace de verrouillage, de clôture ou de FEC sorti de OTF sur l'exercice, une archive, une
	 * déclaration de TVA qui n'est plus un brouillon, une liasse déposée ou un envoi aux impôts. Puis dans cet ordre :
	 * - chaque import terminé se retire par ImportLib::withdraw(), qui garde ses propres refus sauf `numberedSince`, et
	 *   dont le journal, gardé dix ans, porte les pièces, les numéros et les dates de validation effacés, le fichier
	 *   et son empreinte SHA-256. Le fichier s'écrit d'abord dans `dir=`, relu et contrôlé par son empreinte ;
	 * - les écritures saisies dans OTF partent par les gestes du produit (deleteOperations()) ;
	 * - l'exercice vide se supprime par FinancialYearLib::delete().
	 * Un exercice qu'un import terminé a déposé clos (`financialYearStatus` CLOSED) se supprime comme un exercice ouvert :
	 * la clôture vient du fichier, et une clôture par OTF laisserait sa trace au journal (`validatedLog`).
	 * Chaque temps a sa transaction : une panne entre deux laisse l'exercice à moitié vidé, et le script se relance.
	 */
	public static function delete(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out(str_repeat('=', 78));

		// Un import déposé clos pose la clôture sans que OTF ait clôturé : `validatedLog` dit si OTF l'a fait
		$closed = ($eFinancialYear['status'] !== FinancialYear::OPEN or $eFinancialYear['closeDate'] !== NULL);
		$closedByImport = ($closed and \financialYear\Import::model()
			->whereFinancialYear($eFinancialYear)
			->whereStatus(\financialYear\Import::DONE)
			->whereFinancialYearStatus(\financialYear\Import::CLOSED)
			->exists());

		if($closedByImport) {
			$out('  clos par l\'import du fichier, sans clôture par OTF');
		}

		$refusals = array_filter([
			'closed' => (int)($closed and $closedByImport === FALSE),
			// Le livre journal ne supprime rien sur un exercice clos : seules les lignes du fichier y partent, par leur retrait
			'closedOperations' => $closedByImport ? \journal\Operation::model()
				->whereFinancialYear($eFinancialYear)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
				->count() : 0,
			'next' => (int)FinancialYearLib::getNextFinancialYear($eFinancialYear)->notEmpty(),
			'importPending' => \financialYear\Import::model()
				->whereFinancialYear($eFinancialYear)
				->whereStatus('IN', [\financialYear\Import::CREATED, \financialYear\Import::WAITING, \financialYear\Import::IN_PROGRESS, \financialYear\Import::FEEDBACK_TO_TREAT, \financialYear\Import::FEEDBACK_REQUESTED])
				->count(),
			'validatedByOtf' => \journal\Operation::model()
				->whereFinancialYear($eFinancialYear)
				->whereNumber('!=', NULL)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
				->count(),
			'validatedLog' => \securing\Log::model()
				->whereEvent('IN', [\securing\LogSetting::EVENT_FINANCIAL_YEAR_LOCK, \securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_FEC_GENERATION])
				->where('JSON_EXTRACT(data, "$.financialYear.id") = '.(int)$eFinancialYear['id'])
				->count(),
			'archived' => \financialYear\Archive::model()
				->whereFinancialYear($eFinancialYear)
				->count(),
			// La règle que FinancialYearLib::delete() relit sous verrou, jugée avant que deleteOperations() efface les écritures
			'vatDeclaration' => (int)$eFinancialYear->hasVatDeclarationFiled(FALSE),
			'taxReturn' => \taxReturn\Deposit::model()
				->whereFinancialYear($eFinancialYear)
				->count(),
			'transmission' => (int)\company\TeletransmissionLib::hasForFinancialYear($eFinancialYear, FALSE),
		]);

		if($refusals !== []) {
			foreach($refusals as $code => $count) {
				$out('  ! '.$code.' '.$count);
			}
			throw new \Exception('L\'exercice #'.$eFinancialYear['id'].' ne peut pas être supprimé ('.implode(', ', array_keys($refusals)).') : rien n\'est supprimé.');
		}

		$dir = (string)($arguments['dir'] ?? '/tmp/'.$eStructure['id']);

		$cImport = \financialYear\Import::model()
			->select(['id', 'status', 'financialYearStatus', 'filename', 'content', 'rules', 'createdAt', 'updatedAt', 'financialYear' => FinancialYear::getSelection()])
			->whereFinancialYear($eFinancialYear)
			->whereStatus(\financialYear\Import::DONE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		foreach($cImport as $eImport) {

			$cOperation = self::getImportOperations($eImport, $eImport);

			$out('import #'.$eImport['id'].' du '.$eImport['createdAt'].' · '.$cOperation->count().' écritures');

			if($cOperation->empty()) {
				continue;
			}

			$sha256 = hash('sha256', $eImport['content']);
			$path = $dir.'/import-'.$eImport['id'].'.txt';

			$out('  fichier importé       '.$path.' · sha256 '.$sha256);

			if($write) {
				self::writeImportCopy($dir, $path, $eImport['content'], $sha256);
			}

			$eOperationTrace = \journal\Operation::model()
				->select([
					'nPiece' => new \Sql('COUNT(DISTINCT hash)', 'int'),
					'numberMin' => new \Sql('MIN(number)', 'int'),
					'numberMax' => new \Sql('MAX(number)', 'int'),
					'validatedFrom' => new \Sql('MIN(validatedAt)'),
					'validatedTo' => new \Sql('MAX(validatedAt)'),
				])
				->whereId('IN', $cOperation->getIds())
				->whereNumber('!=', NULL)
				->get();

			$out('  pièces validées       '.$eOperationTrace['nPiece'].' · numéros '.$eOperationTrace['numberMin'].' à '.$eOperationTrace['numberMax'].' · '.($eOperationTrace['validatedFrom'] === NULL ? 'sans date de validation' : 'validées du '.$eOperationTrace['validatedFrom'].' au '.$eOperationTrace['validatedTo']));

			$numberedLifted = [
				'nPiece' => $eOperationTrace['nPiece'],
				'numberMin' => $eOperationTrace['numberMin'],
				'numberMax' => $eOperationTrace['numberMax'],
				'validatedFrom' => $eOperationTrace['validatedFrom'],
				'validatedTo' => $eOperationTrace['validatedTo'],
				'filename' => $eImport['filename'],
				'sha256' => $sha256,
				'reason' => 'financial-year-delete',
			];

			self::removeImport($eImport, $cOperation, $write, $out, $numberedLifted, $closedByImport);

		}

		$out('écritures saisies dans OTF');

		self::deleteOperations($eFinancialYear, TRUE, ($write === FALSE), $write, $out, $year);

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour supprimer l\'exercice #'.$eFinancialYear['id'].'.');
			return;
		}

		$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);

		// Pas acceptDelete(), qui refuse un exercice clos : la clôture d'un import a été jugée plus haut, et
		// FinancialYearLib::delete() relit sous verrou les envois aux impôts
		$operations = \journal\OperationLib::countByFinancialYear($eFinancialYear);

		if($operations > 0) {
			throw new \Exception('L\'exercice #'.$eFinancialYear['id'].' porte encore '.$operations.' écriture(s) : il n\'est pas supprimé.');
		}

		FinancialYearLib::delete($eFinancialYear);

		$out('exercice #'.$eFinancialYear['id'].' supprimé.');

	}

	/**
	 * Rend à la saisie les écritures qu'un FEC a déposées validées dans un exercice ouvert, hors à-nouveaux, quand la
	 * structure établit qu'elle les avait laissées en brouillard dans le logiciel d'origine : elle n'y a validé ni clos
	 * aucune période de l'exercice (décidé le 2026-12-14). Le fichier porte un `EcritureNum` et une `ValidDate` sur
	 * chaque ligne, que l'import recopie, que la ligne ait été validée ou non. Une écriture en brouillard se modifie
	 * (BOI-BIC-DECLA-30-10-20-40, § 90) ; une écriture que l'utilisateur a validée ne se modifie plus, dans le
	 * logiciel d'origine comme dans OTF (PCG, art. 1031-3, et BOI-BIC-DECLA-30-10-20-40, § 110), et l'étape ne se joue
	 * pas pour elle. Ni une tenue sans cabinet ni une `ValidDate` égale à la date d'écriture ne prouvent le brouillard :
	 * le fait vient de la structure. Les à-nouveaux gardent leur numéro, ils reportent la clôture du logiciel
	 * d'origine (`\journal\Operation::getWriteRefusal()`), et OTF numérote la suite à partir du leur.
	 *
	 * Rien ne s'écrit tant qu'une raison tient, relue sous le verrou de l'exercice (OperationLib::unvalidateImported()) :
	 * un exercice clos ou suivi d'un autre, un import en cours, une écriture validée par OTF, une trace de
	 * verrouillage, de clôture ou de FEC sorti de OTF, une archive, une déclaration de TVA qui n'est plus un brouillon
	 * ou une ligne qui y est rattachée, une liasse déposée, un envoi aux impôts, ou des à-nouveaux dont les numéros ne
	 * se suivent pas à partir de 1, qui laisseraient un trou dans la suite que le FEC exporte. Le journal de sécurité,
	 * gardé dix ans, porte les numéros et les dates de validation retirés, les fichiers et leur empreinte SHA-256.
	 */
	public static function unvalidate(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		$out('Exercice #'.$eFinancialYear['id'].' du '.$eFinancialYear['startDate'].' au '.$eFinancialYear['endDate'].' · '.$eFinancialYear['status']);
		$out(str_repeat('=', 78));

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'number', 'validatedAt'])
			->whereFinancialYear($eFinancialYear)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
			->whereIsOpening(FALSE)
			->whereNumber('!=', NULL)
			->getCollection();

		if($cOperation->empty()) {
			$out('Aucune écriture importée validée hors à-nouveaux : rien à faire.');
			return;
		}

		$ids = $cOperation->getIds();

		$eOperationTrace = \journal\Operation::model()
			->select([
				'nPiece' => new \Sql('COUNT(DISTINCT hash)', 'int'),
				'numberMin' => new \Sql('MIN(number)', 'int'),
				'numberMax' => new \Sql('MAX(number)', 'int'),
				'validatedFrom' => new \Sql('MIN(validatedAt)'),
				'validatedTo' => new \Sql('MAX(validatedAt)'),
			])
			->whereId('IN', $ids)
			->get();

		$cImport = \financialYear\Import::model()
			->select(['id', 'filename', 'content'])
			->whereFinancialYear($eFinancialYear)
			->whereStatus(\financialYear\Import::DONE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$imports = [];
		foreach($cImport as $eImport) {
			$imports[] = ['id' => $eImport['id'], 'filename' => $eImport['filename'], 'sha256' => hash('sha256', $eImport['content'])];
		}

		$out('écritures à rendre à la saisie  '.$cOperation->count().' lignes · '.$eOperationTrace['nPiece'].' pièces · numéros '.$eOperationTrace['numberMin'].' à '.$eOperationTrace['numberMax'].' · '.($eOperationTrace['validatedFrom'] === NULL ? 'sans date de validation' : 'validées du '.$eOperationTrace['validatedFrom'].' au '.$eOperationTrace['validatedTo']));
		$out('imports terminés de l\'exercice  '.implode(', ', array_map(fn(array $import) => '#'.$import['id'], $imports)));

		$refusals = fn() => self::getUnvalidateRefusals($eFinancialYear, $ids);

		$refused = $refusals();

		if($refused !== []) {
			foreach($refused as $code => $count) {
				$out('  ! '.$code.' '.$count);
			}
			throw new \Exception('Les écritures de l\'exercice #'.$eFinancialYear['id'].' gardent leur validation ('.implode(', ', array_keys($refused)).') : rien n\'est écrit.');
		}

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour rendre ces '.$cOperation->count().' lignes à la saisie.');
			return;
		}

		$trace = fn() => \securing\LogLib::createByValues(\securing\LogSetting::EVENT_FINANCIAL_YEAR_IMPORT_UNVALIDATE, [
			'financialYear' => $eFinancialYear,
			'imports' => $imports,
			'nOperation' => $cOperation->count(),
			'nPiece' => $eOperationTrace['nPiece'],
			'numberMin' => $eOperationTrace['numberMin'],
			'numberMax' => $eOperationTrace['numberMax'],
			'validatedFrom' => $eOperationTrace['validatedFrom'],
			'validatedTo' => $eOperationTrace['validatedTo'],
		]);

		$refused = \journal\OperationLib::unvalidateImported($eFinancialYear, $ids, $refusals, $trace);

		if($refused !== []) {
			throw new \Exception('Les écritures de l\'exercice #'.$eFinancialYear['id'].' gardent leur validation ('.implode(', ', array_keys($refused)).'), relu sous verrou : rien n\'est écrit.');
		}

		FinancialYearLib::deleteCache($eStructure);

		$out($cOperation->count().' lignes rendues à la saisie. OTF les numérotera à la suite du numéro '.\journal\OperationLib::getLastValidationNumber($eFinancialYear).'.');

	}

	/** La règle de TVA des écritures importées avant que l'import la pose (RepriseVatRuleLib). */
	public static function vatRules(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		$year = (string)($arguments['year'] ?? '');

		if($year === '') {
			throw new \Exception('Paramètre requis : year=<AAAA>');
		}

		$eFinancialYear = self::getByClosingYear($year);

		if($eFinancialYear->empty()) {
			throw new \Exception('Aucun exercice ne couvre '.$year);
		}

		RepriseVatRuleLib::run($eStructure, $eFinancialYear, $write, $out);

	}

	/**
	 * Ce qui ferme unvalidate(), chaque raison avec son nombre. `$ids` sont les lignes à rendre à la saisie.
	 */
	private static function getUnvalidateRefusals(FinancialYear $eFinancialYear, array $ids): array {

		// L'état relu, pas celui de l'appelant : ce contrôle se rejoue sous le verrou de l'exercice
		$eFinancialYearRead = FinancialYear::model()
			->select(['id', 'status', 'closeDate'])
			->whereId($eFinancialYear)
			->get();

		// Les numéros qui restent, à-nouveaux et lignes laissées de côté, doivent former la suite 1, 2, … sans trou
		$eOperationKept = \journal\Operation::model()
			->select([
				'nNumber' => new \Sql('COUNT(DISTINCT number)', 'int'),
				'numberMax' => new \Sql('MAX(number)', 'int'),
			])
			->whereFinancialYear($eFinancialYear)
			->whereNumber('!=', NULL)
			->whereId('NOT IN', $ids)
			->get();

		return array_filter([
			'closed' => (int)($eFinancialYearRead['status'] !== FinancialYear::OPEN or $eFinancialYearRead['closeDate'] !== NULL),
			'next' => (int)FinancialYearLib::getNextFinancialYear($eFinancialYear)->notEmpty(),
			'importPending' => \financialYear\Import::model()
				->whereFinancialYear($eFinancialYear)
				->whereStatus('IN', [\financialYear\Import::CREATED, \financialYear\Import::WAITING, \financialYear\Import::IN_PROGRESS, \financialYear\Import::FEEDBACK_TO_TREAT, \financialYear\Import::FEEDBACK_REQUESTED])
				->count(),
			'validatedByOtf' => \journal\Operation::model()
				->whereFinancialYear($eFinancialYear)
				->whereNumber('!=', NULL)
				->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT)
				->count(),
			'numberGap' => (int)(($eOperationKept['numberMax'] ?? 0) !== $eOperationKept['nNumber']),
			'validatedLog' => \securing\Log::model()
				->whereEvent('IN', [\securing\LogSetting::EVENT_FINANCIAL_YEAR_LOCK, \securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE, \securing\LogSetting::EVENT_FINANCIAL_YEAR_FEC_GENERATION])
				->where('JSON_EXTRACT(data, "$.financialYear.id") = '.(int)$eFinancialYear['id'])
				->count(),
			'archived' => \financialYear\Archive::model()
				->whereFinancialYear($eFinancialYear)
				->count(),
			'vatDeclaration' => \vat\Declaration::model()
				->whereFinancialYear($eFinancialYear)
				->whereStatus('!=', \vat\Declaration::DRAFT)
				->count(),
			'vatAttached' => \journal\Operation::model()
				->whereId('IN', $ids)
				->whereVatDeclaration('!=', NULL)
				->count(),
			'taxReturn' => \taxReturn\Deposit::model()
				->whereFinancialYear($eFinancialYear)
				->count(),
			'transmission' => (int)\company\TeletransmissionLib::hasForFinancialYear($eFinancialYear, FALSE),
		]);

	}

	/**
	 * La copie du fichier importé, écrite avant que son import s'efface avec l'exercice, puis relue : un fichier qui ne
	 * rend pas son empreinte arrête tout avant le premier effacement. Le répertoire est créé en 0700, ou refusé s'il
	 * est un lien. Son nom se devine et il a pu être créé par un autre compte du serveur : le fichier se crée donc en 0600,
	 * et ne s'écrit ni sur un fichier ni sur un lien déjà là. Celui d'un passage interrompu se garde s'il rend l'empreinte.
	 */
	private static function writeImportCopy(string $dir, string $path, string $content, string $sha256): void {

		if(is_link($dir)) {
			throw new \Exception($dir.' est un lien : rien n\'est supprimé.');
		}

		if(is_dir($dir) === FALSE and mkdir($dir, 0700, TRUE) === FALSE) {
			throw new \Exception($dir.' ne se crée pas : rien n\'est supprimé.');
		}

		if(is_link($path)) {
			throw new \Exception($path.' est un lien : rien n\'est supprimé.');
		}

		if(is_file($path) === FALSE) {

			$umask = umask(0077);

			try {
				// Le mode x échoue sur un fichier ou un lien posé depuis les contrôles
				$file = fopen($path, 'x');
			} finally {
				umask($umask);
			}

			if($file === FALSE) {
				throw new \Exception($path.' ne se crée pas : rien n\'est supprimé.');
			}

			fwrite($file, $content);
			fclose($file);

		}

		if(hash_file('sha256', $path) !== $sha256) {
			throw new \Exception($path.' ne rend pas l\'empreinte du fichier importé : rien n\'est supprimé.');
		}

	}

	/**
	 * Retire les écritures d'un import terminé et le passe retiré par ImportLib::withdraw(), le chemin du bouton de la
	 * page « Finir la reprise » : les rapprochements bancaires des lignes se défont, et ce qui ferme le bouton ferme
	 * aussi le script, exercice clôturé dans OTF puis rouvert compris (ImportLib::getWithdrawRefusals()).
	 */
	private static function removeImport(\financialYear\Import $eImport, \Collection $cOperation, bool $write, \Closure $out, array $numberedLifted = [], bool $closedByImport = FALSE): void {

		$eFinancialYear = $eImport['financialYear'];

		$refusals = \financialYear\ImportLib::getWithdrawRefusalsLifted(\financialYear\ImportLib::getWithdrawRefusals($eImport, $eFinancialYear, FinancialYearLib::getNextFinancialYear($eFinancialYear), $cOperation, \financialYear\ImportLib::getWithdrawCashflows($cOperation), closedByImport: $closedByImport), $numberedLifted);

		if($refusals !== []) {
			foreach($refusals as $code => $count) {
				$out('  ! '.$code.' '.$count);
			}
			throw new \Exception('L\'import #'.$eImport['id'].' ne peut pas être retiré ('.implode(', ', array_keys($refusals)).') : rien n\'est retiré.');
		}

		$out('  groupes à retirer     '.count(array_unique($cOperation->getColumn('hash'))));

		if($write === FALSE) {
			$out('DRY-RUN : relancer avec write=1 pour retirer les écritures de l\'import #'.$eImport['id'].'.');
			return;
		}

		$fw = new \FailWatch();

		$removed = \financialYear\ImportLib::withdraw($eImport, $cOperation, $numberedLifted, $closedByImport);

		$fw->validate(onKo: function() use($eImport) {
			throw new \Exception('L\'import #'.$eImport['id'].' a changé depuis la lecture, aucune écriture n\'est retirée.');
		});

		$out($removed.' écritures retirées, import #'.$eImport['id'].' retiré.');

	}

	/**
	 * Vide un exercice de ses écritures par les gestes du produit : une écriture née d'un rattachement bancaire part
	 * par « Supprimer les écritures » de son opération bancaire (OperationLib::unlinkCashflow()), et l'opération
	 * repasse en attente ; une écriture née d'un rapprochement ou saisie seule part depuis le livre journal
	 * (OperationLib::delete()). Une écriture saisie sans opération bancaire arrête tout, sauf avec `$alone`.
	 * `$withoutImported` laisse les lignes d'un import FEC, que leur retrait emporte (removeImport()).
	 */
	private static function deleteOperations(FinancialYear $eFinancialYear, bool $alone, bool $withoutImported, bool $write, \Closure $out, string $year): void {

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'date', 'accountLabel', 'type', 'amount', 'description'])
			->whereFinancialYear($eFinancialYear)
			->whereHash('NOT LIKE', '%'.\journal\JournalSetting::HASH_LETTER_FEC_IMPORT, if: $withoutImported)
			->getCollection();

		$cOperationCashflow = \journal\OperationCashflow::model()
			->select(['operation', 'cashflow'])
			->whereOperation('IN', $cOperation)
			->getCollection();

		$operationIdsLinked = $cOperationCashflow->getColumnCollection('operation')->getIds();

		$cOperationAlone = $cOperation->find(fn($eOperation) => in_array($eOperation['id'], $operationIdsLinked) === FALSE);

		if($cOperationAlone->notEmpty()) {

			if($alone === FALSE) {
				throw new \Exception($cOperationAlone->count().' écriture(s) sans opération bancaire sur '.$year.' : '.implode(', ', $cOperationAlone->getIds()));
			}

			// Une pièce dont une ligne est rattachée part avec unlinkCashflow() plus bas : deleteByHash() en
			// emporterait la ligne rattachée sans rendre l'opération bancaire à l'attente.
			$hashesLinked = $cOperation->find(fn($eOperation) => in_array($eOperation['id'], $operationIdsLinked))->getColumn('hash');
			$hashesAlone = array_diff(array_unique($cOperationAlone->getColumn('hash')), $hashesLinked);

			foreach($hashesAlone as $hash) {

				$eOperation = \journal\OperationLib::getByHash($hash)->first();

				if($eOperation->acceptDelete() === FALSE) {
					throw new \Exception('Écritures '.$hash.' : elles ne se suppriment pas depuis le livre journal');
				}

				if($write) {
					\journal\OperationLib::delete($eOperation);
				}

			}

			$out('  '.count($hashesAlone).' pièce(s) saisie(s) sans opération bancaire '.($write ? 'supprimée(s)' : 'à supprimer'));

		}

		$cCashflow = \bank\CashflowLib::getByIds($cOperationCashflow->getColumnCollection('cashflow')->getIds(), sort: ['date' => SORT_ASC], index: 'id');

		foreach($cCashflow as $eCashflow) {

			if($eCashflow->acceptDeallocate()) {

				$cOperationGroup = \journal\OperationLib::getOperationsForUnlink($eCashflow);

				$out('  opération bancaire #'.$eCashflow['id'].' du '.$eCashflow['date'].'  '.self::money($eCashflow['amount']).'  '.$cOperationGroup->count().' écriture(s) '.($write ? 'supprimée(s)' : 'à supprimer').', repasse en attente');

				if($write) {
					\journal\OperationLib::unlinkCashflow($eCashflow, 'delete');
				}

				continue;

			}

			// Des écritures nées d'un rapprochement (une facture, une vente, une pièce de caisse,
			// importés par la précomptabilité) ne se retirent pas depuis l'opération bancaire,
			// acceptDeallocate() les écartant : l'écran les supprime depuis le livre journal
			// (journal/operation.p.php, doDelete). L'opération repasse en attente, le rapprochement
			// reste et perd son accountingHash (replaceAccountingHash()), donc la précomptabilité le
			// repropose à l'import dans la nouvelle tenue (chez une structure, trois paiements de factures).
			$operationIds = $cOperationCashflow
				->find(fn($eOperationCashflow) => $eOperationCashflow['cashflow']->is($eCashflow))
				->getColumnCollection('operation')
				->getIds();

			$hashes = array_unique($cOperation->find(fn($eOperation) => in_array($eOperation['id'], $operationIds))->getColumn('hash'));

			foreach($hashes as $hash) {

				$eOperation = \journal\OperationLib::getByHash($hash)->first();

				if($eOperation->acceptDelete() === FALSE) {
					throw new \Exception('Opération bancaire #'.$eCashflow['id'].' : ses écritures ne se suppriment ni depuis l\'opération ni depuis le livre journal');
				}

				$out('  opération bancaire #'.$eCashflow['id'].' du '.$eCashflow['date'].'  '.self::money($eCashflow['amount']).'  écritures '.$hash.' '.($write ? 'supprimées' : 'à supprimer').' depuis le livre journal, le rapprochement reste');

				if($write) {
					\journal\OperationLib::delete($eOperation);
				}

			}

		}

	}

	public static function status(\structure\Structure $eStructure, array $arguments, bool $write, \Closure $out): void {

		if($eStructure->hasAccounting()) {
			self::statusAccounting($out);
		} else {
			$out(str_repeat('=', 78));
			$out('comptabilité non activée');
		}

		$save = $arguments['save'] ?? NULL;
		$expected = $arguments['expected'] ?? NULL;

		if($save === NULL and $expected === NULL) {
			return;
		}

		$current = \help\FingerprintLib::compute();

		$out(str_repeat('-', 78));
		$out('empreinte de l\'existant : '.substr(md5(json_encode($current)), 0, 12).' · '.count($current).' tables · '.array_sum(array_map(fn($table) => count($table['rows']), $current)).' lignes');

		if($save !== NULL) {

			if(file_put_contents($save, json_encode($current)) === FALSE) {
				throw new \Exception('Empreinte impossible à écrire : '.$save);
			}

			$out('empreinte enregistrée dans '.$save);

		}

		if($expected !== NULL) {

			if(is_readable($expected) === FALSE) {
				throw new \Exception('Empreinte illisible : '.$expected);
			}

			$differences = \help\FingerprintLib::compare(json_decode(file_get_contents($expected), TRUE), $current);

			if($differences === []) {
				$out('empreinte identique à celle de la répétition ('.$expected.')');
				return;
			}

			$out('ÉCHEC : l\'existant a bougé depuis la copie de répétition');

			foreach($differences as $difference) {
				$out('  '.$difference);
			}

			throw new \Exception('Existant différent de la répétition : reprendre une copie de la prod et répéter avant de lancer.');

		}

		return;

	}

}
?>

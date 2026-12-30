<?php
namespace proof;

/**
 * Un relevé bancaire reçu en justificatif part dans les imports de la banque (`Proof::isBankStatement()`) : une banque
 * que la connexion bancaire n'atteint pas peut envoyer chaque relevé PDF à l'adresse de dépôt des justificatifs, et
 * l'import du relevé crée les opérations bancaires. Le justificatif garde l'import qu'il a fait naître
 * (`Proof.bankImport`), ou ce qui l'a retenu (`Proof.bankImportRefusal`).
 *
 * L'envoi part de la file (`TREAT`), poussée par chaque écriture de la nature (`ProofLib::update()`), lecture comme
 * correction à la main : un refus de l'import n'a pas à se mêler aux messages de la correction. Le choix du compte à
 * la main l'appelle directement (`send()`), et son refus se lit sur la fiche rechargée, comme celui de la file.
 *
 * L'adresse d'un expéditeur s'imite, et rien ne la vérifie à la réception. Un relevé reçu par e-mail ne part donc de
 * lui-même que si une personne qui gère la comptabilité a déjà importé, sur le compte de son IBAN, un relevé de la même
 * adresse (`isSenderValidated()`, décidé le 2026-12-23), membre de la structure ou non. Reçu au-dessus de la note de
 * spam, il attend une personne même d'une adresse validée (décidé le 2026-12-25).
 *
 * « Ignorer » (`ignore()`, décidé le 2026-12-23) fait taire ce relevé et les suivants du même expéditeur et du même IBAN :
 * la fiche ne les propose plus, et la file ne les fait pas partir, même validés. Importer l'un d'eux à la main n'importe
 * que lui, et ne vaut que pour ceux qui arrivent ensuite (`removeIgnored()`).
 *
 * L'IBAN du relevé ne part chez aucun modèle de langue (décidé le 2026-12-16) : il se cherche ici, dans la couche de
 * texte du PDF lue sur le serveur, se compare aux comptes, et ne s'écrit ni ne s'affiche nulle part.
 */
class BankStatementLib {

	const TREAT = 'proof.bank-statement';

	// Le refus de l'import au dépôt (`\bank\ImportLib::importStatement()`), tel que le justificatif le garde
	const REFUSALS = [
		'Import::pdfRealService' => Proof::REAL_SERVICE,
		'Import::pdfTest' => Proof::TEST,
		'Import::pdfSize' => Proof::SIZE,
		'Import::pdfFormat' => Proof::FORMAT,
		'Import::pdfLocked' => Proof::LOCKED,
		'Import::pdfUnreadable' => Proof::UNREADABLE,
		'Import::pdfPages' => Proof::PAGES,
		'Import::pdfFiles' => Proof::FILES,
		'Import::pdfImported' => Proof::IMPORTED,
	];

	public static function push(Proof $eProof): void {

		\queue\QueueLib::push(\structure\Structure::getConnected()['id'], self::TREAT, $eProof['id']);

	}

	public static function treatByTask(\queue\Task $eTask): void {

		$eStructure = \structure\StructureLib::getById($eTask['reference']);

		if($eStructure->empty()) {
			return;
		}

		// Ouverte avant ses fonctionnalités : la file sert ses tâches dans un seul processus, où la structure de la
		// tâche précédente ne borne pas celle-ci
		\structure\StructureLib::connectDatabase($eStructure);

		if($eStructure->conf(\structure\Feature::class)['hasAccounting'] === FALSE) {
			return;
		}

		self::send($eStructure, new Proof(['id' => $eTask['element']]));

	}

	/**
	 * Envoie le relevé dans les imports du compte `$eBankAccount`, choisi à la main, ou à défaut du compte que désigne
	 * le relevé (`getBankAccount()`). Sans compte désigné, d'un expéditeur que personne n'a validé pour lui, ou au-dessus de
	 * la note de spam, rien ne part, et la fiche propose de choisir le compte. Un relevé déjà parti ne repart pas, et un
	 * fichier déjà importé sur le compte se rattache à son import sans repartir à la lecture. Un relevé retiré de la banque,
	 * refusé ou ignoré ne repart que vers un compte choisi à la main (`isStopped()`).
	 *
	 * L'import ouvre sa propre transaction et y pousse sa lecture : l'appel ne se fait dans aucune transaction de
	 * Proof. Deux envois à la même seconde peuvent donc faire deux imports, que la garde d'empreinte de l'import
	 * refuse.
	 */
	public static function send(\structure\Structure $eStructure, Proof $eProof, \bank\BankAccount $eBankAccount = new \bank\BankAccount()): void {

		$eProof = Proof::model()
			->select(['id', 'status', 'nature', 'fileName', 'files', 'email', 'createdBy', 'erasedAt', 'bankImport', 'bankImportRefusal'])
			->whereId($eProof)
			->get();

		if(
			$eProof->empty() or
			$eProof['status'] !== Proof::ACTIVE or
			$eProof->isBankStatement() === FALSE or
			self::isSent($eProof) or
			($eBankAccount->empty() and self::isStopped($eProof)) or
			$eProof['erasedAt'] !== NULL
		) {
			return;
		}

		$isChosen = $eBankAccount->notEmpty();
		$eProof['cFile'] = FileLib::getByProof($eProof);

		$file = tempnam(sys_get_temp_dir(), 'proof-statement-');

		try {

			if(FileLib::write($eProof, $file) === FALSE) {
				self::writeRefusal($eProof, Proof::UNREADABLE, $isChosen);
				return;
			}

			if($isChosen === FALSE) {

				$ibansIgnored = [];

				// Un inconnu envoie le PDF d'une adresse que personne n'a validée, pour aucun compte : il ne se lit que pour
				// savoir s'il est ignoré, sans retenir la file
				$isExpected = ($eProof['email']->empty() or self::getBankAccountsValidated($eProof)->notEmpty());

				if($isExpected or StatementIgnoredLib::hasAny()) {

					$text = self::getText((string)file_get_contents($file), $isExpected ? \bank\BankSetting::IMPORT_PDF_TEXT_TIMEOUT : ProofSetting::STATEMENT_IBAN_TIMEOUT);

					$eBankAccount = self::getBankAccountByText($eStructure, $eProof, $text);
					$ibansIgnored = self::getIbansIgnored($eProof, $text);

					if(self::isIgnored($ibansIgnored, $text, $eBankAccount)) {
						self::write($eProof, new \bank\Import(), Proof::IGNORED);
						return;
					}

				}

				// Ignoré pour un autre IBAN que celui du compte, le relevé est peut-être celui de cet autre : il attend
				if($ibansIgnored !== [] or $eBankAccount->empty() or self::isSenderValidated($eProof, $eBankAccount) === FALSE) {
					self::writeRefusal($eProof, Proof::ACCOUNT, $isChosen);
					return;
				}

				// Une personne a pu l'ignorer pendant la lecture du PDF. Le dépôt dans la banque, lui, ne se rejoue pas sous le
				// verrou du justificatif : l'import relit ses gardes sous celui du compte, que cette transaction fausserait
				if(Proof::model()->whereId($eProof)->whereBankImportRefusal(Proof::IGNORED)->exists()) {
					return;
				}

			}

			$eImport = self::getImported($eBankAccount, sha1_file($file));

			if($eImport->notEmpty()) {
				self::write($eProof, $eImport, NULL);
				return;
			}

			$fw = new \FailWatch();

			$eImport = \bank\ImportLib::importStatement($eStructure, $eBankAccount, $file, $eProof['fileName']);

			if($fw->ok()) {
				\securing\LogLib::createByValues(\securing\LogSetting::EVENT_BANK_ACCOUNT_IMPORT, $eBankAccount);
				self::write($eProof, $eImport, NULL);
				return;
			}

			// Un import passé entre la recherche et le dépôt porte le même fichier : le relevé s'y rattache. Sans import
			// retrouvé, le refus de la banque reste sur le justificatif (`IMPORTED`)
			if($fw->has('Import::pdfImported')) {

				$eImport = self::getImported($eBankAccount, sha1_file($file));

				if($eImport->notEmpty()) {
					self::write($eProof, $eImport, NULL);
					return;
				}

			}

			self::writeRefusal($eProof, self::getRefusal($fw), $isChosen);

		} finally {
			unlink($file);
		}

	}

	/**
	 * Le premier fail connu que l'import a levé. Un fail qu'aucun refus ne nomme se lit comme un fichier illisible :
	 * la fiche propose alors l'envoi de nouveau.
	 */
	private static function getRefusal(\FailWatch $fw): string {

		foreach($fw->get() as [, $failName]) {
			if(array_key_exists($failName, self::REFUSALS)) {
				return self::REFUSALS[$failName];
			}
		}

		return Proof::UNREADABLE;

	}

	/**
	 * L'import du même fichier sur le compte, que l'import refuserait de relire (`\bank\ImportLib::importStatement()`,
	 * même empreinte, ni refusé ni en erreur).
	 */
	private static function getImported(\bank\BankAccount $eBankAccount, string $fileHash): \bank\Import {

		return \bank\Import::model()
			->select(['id'])
			->whereAccount($eBankAccount)
			->whereFileHash($fileHash)
			->whereStatus('NOT IN', [\bank\Import::REFUSED, \bank\Import::ERROR])
			->sort(['id' => SORT_ASC])
			->get();

	}

	/**
	 * Le compte où le relevé part de lui-même, vide quand il attend le choix du compte sur sa fiche :
	 * - le compte actif dont l'IBAN, ou celui de sa connexion bancaire, s'imprime dans la couche de texte du PDF, s'il est
	 *   le seul à le porter ;
	 * - sans IBAN qui désigne un compte, le seul compte actif de la structure, pour un relevé que dépose un membre qui
	 *   gère la comptabilité (`isDepositedByManager()`) : rien d'autre ne dit que le relevé est celui de ce compte.
	 *
	 * Un PDF sans couche de texte, scanné ou photographié, n'envoie rien de lui-même : son IBAN ne se lirait que par
	 * l'image, et l'import de la banque l'enverrait de nouveau à l'OCR.
	 */
	public static function getBankAccount(\structure\Structure $eStructure, Proof $eProof, string $pdf): \bank\BankAccount {
		return self::getBankAccountByText($eStructure, $eProof, self::getText($pdf, \bank\BankSetting::IMPORT_PDF_TEXT_TIMEOUT));
	}

	private static function getBankAccountByText(\structure\Structure $eStructure, Proof $eProof, ?string $text): \bank\BankAccount {

		if($text === NULL) {
			return new \bank\BankAccount();
		}

		$cBankAccount = \bank\BankAccountLib::getAll('id');
		$cBankAccountIban = self::findByIban($cBankAccount, $text);

		// Deux comptes actifs peuvent porter le même IBAN, par une connexion bancaire ou une réactivation : aucun ne
		// l'emporte, et le relevé attend le choix du compte sur sa fiche
		if($cBankAccountIban->notEmpty()) {
			return ($cBankAccountIban->count() === 1) ? $cBankAccountIban->first() : new \bank\BankAccount();
		}

		return ($cBankAccount->count() === 1 and self::isDepositedByManager($eStructure, $eProof)) ? $cBankAccount->first() : new \bank\BankAccount();

	}

	/**
	 * Le compte présélectionné sur la fiche, vide quand la personne le choisit elle-même : le seul compte actif dont
	 * l'IBAN s'imprime sur le relevé, jamais le repli de `getBankAccount()` sur le compte unique. Le compte dont l'import
	 * vient de refuser le relevé comme celui d'un autre compte ne se propose pas de nouveau.
	 */
	private static function getBankAccountForChoice(Proof $eProof, \Collection $cBankAccount, ?string $text): \bank\BankAccount {

		$eProof->expects(['eBankImport']);

		if($text === NULL) {
			return new \bank\BankAccount();
		}

		$cBankAccountIban = self::findByIban($cBankAccount, $text);

		if($cBankAccountIban->count() !== 1) {
			return new \bank\BankAccount();
		}

		$eBankAccount = $cBankAccountIban->first();
		$eImport = $eProof['eBankImport'];

		if(
			$eImport->notEmpty() and
			$eImport['status'] === \bank\Import::REFUSED and
			$eImport['refusal'] === \bank\Import::ACCOUNT and
			$eImport['account']->is($eBankAccount)
		) {
			return new \bank\BankAccount();
		}

		return $eBankAccount;

	}

	/**
	 * Le contenu du relevé, ou NULL sans fichier. Un PDF est toujours seul : plusieurs fichiers sont des photos, sans
	 * couche de texte.
	 */
	private static function getContent(Proof $eProof): ?string {

		$cFile = FileLib::getByProof($eProof);

		return $cFile->empty() ? NULL : FileLib::getContent($cFile->first());

	}

	/** La couche de texte du PDF, ou NULL quand elle est absente ou ne se lit pas en `$timeout` secondes de calcul. */
	private static function getText(string $pdf, int $timeout): ?string {

		$output = \media\GhostscriptLib::getText($pdf, $timeout, \bank\BankSetting::IMPORT_PDF_TEXT_LENGTH);

		if($output === NULL or $output['code'] !== 0 or $output['cut'] or trim($output['output']) === '') {
			return NULL;
		}

		return $output['output'];

	}

	/** Les comptes dont l'IBAN, ou celui de leur connexion bancaire, s'imprime dans le texte. */
	private static function findByIban(\Collection $cBankAccount, string $text): \Collection {

		$ibans = self::getIbans($text);

		return $cBankAccount->find(fn(\bank\BankAccount $eBankAccount) => array_intersect(self::getIbansByAccount($eBankAccount), $ibans) !== []);

	}

	/** L'IBAN du compte et celui de sa connexion bancaire, tels que `getIbans()` les lit. */
	private static function getIbansByAccount(\bank\BankAccount $eBankAccount): array {
		return array_map(self::normalizeIban(...), array_filter([$eBankAccount['iban'], $eBankAccount['enableBankingIban']], fn(?string $iban) => $iban !== NULL));
	}

	/**
	 * Vrai pour un relevé qui n'est pas venu par e-mail, ou quand une personne a déjà importé sur ce compte, celui de son
	 * IBAN, un relevé de la même adresse. Faux tant qu'aucun compte n'est désigné : l'adresse seule ne valide rien. Faux
	 * aussi au-dessus de la note de spam : un faux relevé imiterait justement l'adresse validée.
	 */
	public static function isSenderValidated(Proof $eProof, \bank\BankAccount $eBankAccount): bool {

		$eProof->expects(['email']);

		if($eProof['email']->empty()) {
			return TRUE;
		}

		return (
			$eBankAccount->notEmpty() and
			self::getBankAccountsValidated($eProof)->contains(fn(\bank\BankAccount $eBankAccountValidated) => $eBankAccountValidated->is($eBankAccount)) and
			EmailLib::isSpam($eProof['email']) === FALSE
		);

	}

	/**
	 * Les comptes où une personne a importé un relevé de la même adresse. La validation se lit sur ces imports, sans rien
	 * enregistrer de plus : refusé, en erreur ou supprimé, un import ne valide plus. Un import parti de la file n'a pas
	 * d'auteur et ne valide rien, même quand une personne y rattache ensuite le même fichier : le compte attend l'envoi
	 * d'un autre relevé.
	 *
	 * Supprimer dans la banque un import plus récent que cet envoi retire aussi la validation, que le relevé soit parti
	 * seul ou à la main : il pouvait être un faux, envoyé sous la même adresse. Un import supprimé ne dit plus son compte,
	 * la validation tombe donc pour tous ceux de l'adresse.
	 */
	private static function getBankAccountsValidated(Proof $eProof): \Collection {

		$eProof->expects(['email']);

		$fromEmail = self::getSender($eProof);

		$mImportKept = new \bank\ImportModel()->where('s1.id', new \Sql('m1.bankImport'));

		$lastWithdrawn = self::getModelBySender($fromEmail)
			->where('NOT '.$mImportKept->existsSql())
			->getValue(new \Sql('MAX(m1.bankImport)', 'int'));

		$mImport = new \bank\ImportModel()
			->where('s1.id', new \Sql('m1.bankImport'))
			->whereStatus('NOT IN', [\bank\Import::REFUSED, \bank\Import::ERROR])
			->whereCreatedBy('!=', NULL);

		return self::getModelBySender($fromEmail)
			->select(['bankImport' => ['account']])
			->where('m1.bankImport', '>', $lastWithdrawn ?? 0)
			->where($mImport->existsSql())
			->getCollection()
			->getColumnCollection('bankImport')
			->getColumnCollection('account');

	}

	/**
	 * « Ignorer » : le relevé n'est plus proposé à l'import, ni les suivants du même expéditeur et du même IBAN. Sans
	 * expéditeur, ou sans un seul IBAN lu, le geste ne vaut que pour ce relevé. Son import refusé ou supprimé reste sur
	 * lui, `getBankAccountsValidated()` y lit que la validation est tombée.
	 */
	public static function ignore(Proof $eProof): void {

		// Lu avant le verrou, que la lecture du PDF tiendrait plusieurs secondes
		$content = self::getContent($eProof);
		$senderIban = ($content === NULL) ? NULL : self::getSenderIban($eProof, self::getText($content, ProofSetting::STATEMENT_IBAN_TIMEOUT));

		Proof::model()->beginTransaction();

			$eProofLocked = Proof::model()
				->select(['id', 'status', 'nature', 'erasedAt', 'bankImport'])
				->whereId($eProof)
				->getForUpdate();

			if(
				$eProofLocked->empty() or
				$eProofLocked->acceptBankStatement() === FALSE or
				self::isSent($eProofLocked)
			) {

				Proof::model()->commit();
				Proof::fail('bankStatement.sent');

				return;

			}

			self::write($eProofLocked, $eProofLocked['bankImport'], Proof::IGNORED);

			if($senderIban !== NULL) {
				StatementIgnoredLib::createBySenderIban($senderIban);
			}

		Proof::model()->commit();

		if($senderIban !== NULL) {
			self::pushBySender($eProof);
		}

	}

	/**
	 * Importé à la main sur `$eBankAccount`, le relevé ne laisse plus ignorer les prochains du même expéditeur pour ce
	 * compte, que la fiche annonce importer (`isStatementNext`). Rien ne change quand l'IBAN du compte ne s'y lit pas.
	 *
	 * La lecture de l'import donne son IBAN à un compte qui n'en a pas (`BankAccountLib::updateIbanRead()`) : le seul qui
	 * s'imprime sur le relevé vaut alors pour lui, sauf celui d'un autre compte, que cette lecture ne lui donnera pas.
	 */
	public static function removeIgnored(Proof $eProof, \bank\BankAccount $eBankAccount): void {

		if(StatementIgnoredLib::hasAny() === FALSE) {
			return;
		}

		$content = self::getContent($eProof);

		if($content === NULL) {
			return;
		}

		$text = self::getText($content, ProofSetting::STATEMENT_IBAN_TIMEOUT);
		$ibansAccount = self::getIbansByAccount($eBankAccount);

		if($ibansAccount !== []) {
			$senderIbans = array_values(self::getSenderIbans($eProof, array_intersect(self::getIbans($text), $ibansAccount)));
		} else {
			$senderIban = self::getSenderIban($eProof, $text);
			$cBankAccountOther = \bank\BankAccountLib::getAll('id')->find(fn(\bank\BankAccount $eBankAccountOther) => $eBankAccountOther->is($eBankAccount) === FALSE);
			$senderIbans = ($senderIban !== NULL and self::findByIban($cBankAccountOther, $text)->empty()) ? [$senderIban] : [];
		}

		StatementIgnoredLib::deleteBySenderIbans($senderIbans);

	}

	/** Les IBAN lus dans le relevé que la structure ignore pour son expéditeur. */
	private static function getIbansIgnored(Proof $eProof, ?string $text): array {

		$senderIbans = self::getSenderIbans($eProof, self::getIbans($text));

		return array_keys(array_intersect($senderIbans, StatementIgnoredLib::getBySenderIbans(array_values($senderIbans))));

	}

	/**
	 * Vrai pour le relevé d'un expéditeur et d'un IBAN ignorés : le seul IBAN qui s'y lit, ou celui du compte qu'il désigne
	 * quand il en cite plusieurs. `$ibansIgnored` vient de `getIbansIgnored()`.
	 */
	private static function isIgnored(array $ibansIgnored, ?string $text, \bank\BankAccount $eBankAccount): bool {

		if($ibansIgnored === []) {
			return FALSE;
		}

		return (
			count(array_filter(self::getIbans($text), \bank\BankAccountLib::isIban(...))) === 1 or
			($eBankAccount->notEmpty() and array_intersect(self::getIbansByAccount($eBankAccount), $ibansIgnored) !== [])
		);

	}

	/**
	 * L'expéditeur et l'IBAN du relevé, tels que `ignore()` les garde. NULL pour un relevé qui n'est pas venu par e-mail,
	 * sans IBAN lu ou qui en cite plusieurs : ignorer un compte personnel dont le relevé cite le compte professionnel
	 * ferait taire ceux du second.
	 */
	private static function getSenderIban(Proof $eProof, ?string $text): ?string {

		$senderIbans = self::getSenderIbans($eProof, self::getIbans($text));

		return (count($senderIbans) === 1) ? current($senderIbans) : NULL;

	}

	/**
	 * L'expéditeur du relevé et chacun de ces IBAN, par IBAN, tels que `StatementIgnored` les garde : le début d'une
	 * empreinte, trop court pour rendre l'IBAN. Vide pour un relevé qui n'est pas venu par e-mail.
	 */
	private static function getSenderIbans(Proof $eProof, array $ibans): array {

		$eProof->expects(['email']);

		$ibans = array_filter($ibans, \bank\BankAccountLib::isIban(...));

		if($eProof['email']->empty() or $ibans === []) {
			return [];
		}

		$sender = self::getSender($eProof);
		$senderIbans = [];

		foreach($ibans as $iban) {
			$senderIbans[$iban] = substr(hash('sha256', $sender.$iban), 0, 8);
		}

		return $senderIbans;

	}

	/**
	 * Remet dans la file les autres relevés de la même adresse qui attendent une validation : la file rejuge chacun sur son
	 * IBAN, et celui que le geste ne concerne pas attend toujours. Un relevé à la corbeille, ignoré, ou dont l'import a été
	 * refusé ou supprimé, n'attend pas ce choix, il ne repart pas de lui-même.
	 */
	public static function pushBySender(Proof $eProof): void {

		$eProof->expects(['email']);

		if($eProof['email']->empty()) {
			return;
		}

		$cProof = self::getModelBySender(self::getSender($eProof))
			->select(['id'])
			->where('m1.id', '!=', $eProof)
			->where('m1.status', Proof::ACTIVE)
			->where('m1.bankImport IS NULL')
			->where('m1.bankImportRefusal', Proof::ACCOUNT)
			->getCollection();

		\queue\QueueLib::pushByElements(\structure\Structure::getConnected()['id'], self::TREAT, $cProof->getIds());

	}

	/** L'adresse qui a envoyé le relevé, en minuscules. */
	private static function getSender(Proof $eProof): string {

		$fromEmail = Email::model()
			->whereId($eProof['email'])
			->getValue('fromEmail');

		return mb_strtolower($fromEmail);

	}

	/**
	 * Les relevés bancaires reçus d'une adresse, sans la casse mais à la lettre près : la colonne tient `é` et `e` pour
	 * égaux, et l'adresse d'un domaine voisin passerait pour celle de la banque.
	 */
	private static function getModelBySender(string $fromEmail): ProofModel {

		return new ProofModel()
			->join(Email::model(), 'm1.email = m2.id')
			->where('m1.nature', Proof::BANK_STATEMENT)
			// La table des e-mails est parcourue en entier, aucun index ne servant sous LOWER() : elle ne porte que ceux que
			// la structure a reçus, et la recherche part une fois par fiche, par tâche ou par envoi, jamais par ligne de liste
			->where(new \Sql('LOWER(m2.fromEmail) COLLATE utf8mb4_bin'), '=', $fromEmail);

	}

	/**
	 * Déposé à la main par un membre qui gère la comptabilité : ni reçu par e-mail, ni déposé par une clé d'API, ni par
	 * un membre qui ne fait que déposer.
	 */
	public static function isDepositedByManager(\structure\Structure $eStructure, Proof $eProof): bool {

		$eProof->expects(['email', 'createdBy']);

		return (
			$eProof['email']->empty() and
			$eProof['createdBy']->notEmpty() and
			$eProof->isDepositedByApi() === FALSE and
			\structure\StructureSetting::hasAccountingApp() and
			$eStructure->isRoleBy($eProof['createdBy'], 'accounting', \structure\Role::FULL)
		);

	}

	/**
	 * Les IBAN d'un texte, sans espaces et en capitales, groupés par quatre ou d'un seul tenant
	 * (FR76 2157 0000 0112 3456 7890 100).
	 *
	 * @return string[]
	 */
	public static function getIbans(?string $text): array {

		$ibans = [];

		if($text !== NULL and preg_match_all('/\b[A-Z]{2}[0-9]{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,3})?\b/', mb_strtoupper($text), $matches) > 0) {
			foreach($matches[0] as $match) {
				$ibans[] = self::normalizeIban($match);
			}
		}

		return array_values(array_unique($ibans));

	}

	public static function normalizeIban(string $iban): string {
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $iban));
	}

	private static function write(Proof $eProof, \bank\Import $eImport, ?string $refusal): void {

		$eProof['bankImport'] = $eImport;
		$eProof['bankImportRefusal'] = $refusal;

		ProofLib::update($eProof, ['bankImport', 'bankImportRefusal']);

	}

	/**
	 * Ce qui a retenu le relevé, relu sous verrou : la file (`$isChosen` faux) n'efface pas le choix d'une personne qui l'a
	 * ignoré entre-temps, il repartirait comme un relevé qui attend.
	 */
	private static function writeRefusal(Proof $eProof, string $refusal, bool $isChosen): void {

		Proof::model()->beginTransaction();

			$eProofLocked = Proof::model()
				->select(['id', 'bankImportRefusal'])
				->whereId($eProof)
				->getForUpdate();

			if($isChosen or $eProofLocked->empty() or $eProofLocked['bankImportRefusal'] !== Proof::IGNORED) {
				self::write($eProof, new \bank\Import(), $refusal);
			}

		Proof::model()->commit();

	}

	/**
	 * Le relevé est parti dans un import que la banque n'a ni refusé ni laissé en erreur. Un import refusé après la
	 * lecture, par exemple parce que le relevé est celui d'un autre compte, laisse le relevé repartir vers un autre.
	 */
	public static function isSent(Proof $eProof): bool {

		$eProof->expects(['bankImport']);

		if($eProof['bankImport']->empty()) {
			return FALSE;
		}

		return \bank\Import::model()
			->whereId($eProof['bankImport'])
			->whereStatus('NOT IN', [\bank\Import::REFUSED, \bank\Import::ERROR])
			->exists();

	}

	/**
	 * Parti puis retiré de la banque, refusé par l'import, ou ignoré, le relevé ne repart que vers un compte choisi à la
	 * main. La correction de sa fiche et sa restauration le remettent dans la file, qui garde alors son import et son refus.
	 */
	private static function isStopped(Proof $eProof): bool {

		$eProof->expects(['bankImport', 'bankImportRefusal']);

		return (
			$eProof['bankImport']->notEmpty() or
			($eProof['bankImportRefusal'] !== NULL and $eProof['bankImportRefusal'] !== Proof::ACCOUNT)
		);

	}

	/**
	 * L'import du relevé et les comptes où l'envoyer, pour la fiche. Un import supprimé dans la banque se lit vide :
	 * le justificatif dit seulement qu'il est parti. Les comptes ne se proposent qu'à qui peut importer un relevé
	 * (`$canImport`, comme la page des imports), avec celui de son IBAN présélectionné (`eBankAccountIban`).
	 * `isSenderValidated` dit si un relevé que la file n'a pas encore jugé partira seul : pour qui ne lit pas l'IBAN, dès
	 * que son adresse est validée pour un compte, sous la note de spam, et que la structure n'ignore aucun relevé.
	 *
	 * Un relevé ignoré (`isStatementIgnored`) ne montre plus rien de son import, sauf rouvert par « Importer le relevé »
	 * (`$reopen`), où « Ignorer » ne se propose plus (`isStatementIgnorable`). `isStatementNext` dit que
	 * l'importer sur le compte de son IBAN fera partir seuls les prochains : faux quand la banque y a déjà le fichier,
	 * l'import ne validant alors rien à coup sûr, ou quand le relevé cite un autre IBAN ignoré.
	 *
	 * L'IBAN se lit dans le PDF à chaque affichage du choix, faute d'être gardé : la fiche seule remplit ces propriétés,
	 * jamais une liste ni l'API.
	 */
	public static function fillProof(Proof $eProof, bool $canImport, bool $reopen = FALSE): void {

		$eProof->expects(['nature', 'bankImport', 'bankImportRefusal', 'email']);

		$eProof['eBankImport'] = new \bank\Import();
		$eProof['cBankAccount'] = new \Collection();
		$eProof['eBankAccountIban'] = new \bank\BankAccount();
		$eProof['isSenderValidated'] = TRUE;
		$eProof['isStatementNext'] = FALSE;
		$eProof['isStatementIgnorable'] = FALSE;
		$eProof['isStatementIgnored'] = ($eProof['bankImportRefusal'] === Proof::IGNORED and $reopen === FALSE);

		if(
			$eProof->isBankStatement() === FALSE or
			$eProof['isStatementIgnored']
		) {
			return;
		}

		$ibansIgnored = [];

		if($eProof['bankImport']->notEmpty()) {

			$eProof['eBankImport'] = \bank\Import::model()
				->select(['id', 'filename', 'status', 'refusal', 'result', 'startDate', 'endDate', 'createdAt', 'account' => ['description']])
				->whereId($eProof['bankImport'])
				->get();

		}

		if($canImport and self::isSent($eProof) === FALSE) {

			$eProof['cBankAccount'] = \bank\BankAccountLib::getAll('id');

			// À la corbeille ou sans son fichier, la fiche ne propose pas le choix du compte
			if($eProof->acceptBankStatement()) {

				$content = self::getContent($eProof);
				$text = ($content === NULL) ? NULL : self::getText($content, ProofSetting::STATEMENT_IBAN_TIMEOUT);

				$eProof['eBankAccountIban'] = self::getBankAccountForChoice($eProof, $eProof['cBankAccount'], $text);

				if(StatementIgnoredLib::hasAny()) {
					$ibansIgnored = self::getIbansIgnored($eProof, $text);
				}

				// Le geste sur un autre relevé fait taire celui-ci, que la file ne l'ait pas encore jugé ou que l'import l'ait refusé
				if(
					$reopen === FALSE and
					$eProof['bankImport']->empty() and
					self::isIgnored($ibansIgnored, $text, $eProof['eBankAccountIban'])
				) {
					$eProof['isStatementIgnored'] = TRUE;
					return;
				}

				$eProof['isStatementIgnorable'] = ($reopen === FALSE);

				$eProof['isStatementNext'] = (
					$eProof['email']->notEmpty() and
					$eProof['eBankAccountIban']->notEmpty() and
					array_diff($ibansIgnored, self::getIbansByAccount($eProof['eBankAccountIban'])) === [] and
					self::getImported($eProof['eBankAccountIban'], sha1($content))->empty()
				);

			}

		}

		if($eProof['bankImport']->empty() and $eProof['bankImportRefusal'] === NULL and $eProof['email']->notEmpty()) {
			$eProof['isSenderValidated'] = $canImport ?
				($ibansIgnored === [] and self::isSenderValidated($eProof, $eProof['eBankAccountIban'])) :
				(StatementIgnoredLib::hasAny() === FALSE and self::getBankAccountsValidated($eProof)->notEmpty() and EmailLib::isSpam($eProof['email']) === FALSE);
		}

	}

}
?>

<?php
namespace mail;

class ContactLib extends ContactCrud {

	public static function getByUser(\user\User $eUser): \Collection {

		return Contact::model()
			->select(Contact::getSelection() + [
				'structure' => ['name', 'logo']
			])
			->whereEmail($eUser['email'])
			->getCollection();

	}

	public static function hasNewsletter(\user\User $eUser): bool {

		if(
			MailSetting::NEWSLETTER_STRUCTURE === NULL or
			$eUser['email'] === NULL
		) {
			return FALSE;
		}

		return Contact::model()
			->whereStructure(MailSetting::NEWSLETTER_STRUCTURE)
			->whereEmail($eUser['email'])
			->whereNewsletter(TRUE)
			->or(
				fn() => $this->whereOptIn(TRUE),
				fn() => $this->whereOptIn(NULL)
			)
			->exists();

	}

	public static function getSearch(\structure\Structure $eStructure, array $data = []): \Search {

		$cShop = \shop\ShopLib::getByStructure($eStructure);
		$eShop = var_filter($data['shop'] ?? NULL, 'shop\Shop');

		// Le filtre lit les ventes de la boutique sans les borner à la structure : une boutique
		// d'une autre structure livrerait les adresses de ses clients.
		if(
			$eShop->notEmpty() and
			$cShop->offsetExists($eShop['id']) === FALSE
		) {
			$eShop = new \shop\Shop();
		}

		return new \Search([
			'source' => var_filter($data['source'] ?? NULL, '?string'),
			'email' => var_filter($data['email'] ?? NULL),
			'shop' => $eShop,
			'group' => var_filter($data['group'] ?? NULL, 'selling\CustomerGroup'),
			'optIn' => var_filter($data['optIn'] ?? NULL, '?string'),
			'newsletter' => var_filter($data['newsletter'] ?? NULL, '?string'),
			'category' => var_filter($data['category'] ?? NULL, [\selling\Customer::PRIVATE, \selling\Customer::PRO]),
			'cShop' => $cShop
		], var_filter($data['sort'] ?? NULL, default: 'createdAt-'));

	}

	/**
	 * L'inscription à l'infolettre est ouverte à tout l'internet et inscrit une adresse que rien n'a vérifiée : le nombre
	 * d'inscriptions depuis un même poste se borne, comme sur le site d'une structure (`\website\ContactLib::checkThrottle()`).
	 */
	public static function checkThrottle(): bool {

		if(\user\ThrottleLib::acceptContact() === FALSE) {
			return Contact::fail('throttled');
		}

		return TRUE;

	}

	public static function registerNewsletter(Contact $e): void {

		if(self::registerOptIn($e['structure'], $e['email'], TRUE) === FALSE) {
			return;
		}

		if($e['structure']['id'] === MailSetting::NEWSLETTER_STRUCTURE) {
			return;
		}

		$structureEmail = $e['structure']['legalEmail'];

		if($structureEmail === NULL) {
			throw new \Exception('Missing structure email');
		}

		\structure\Structure::model()
			->select(\structure\StructureElement::getSelection())
			->get($e['structure']);

		new \mail\SendLib()
			->setTo($structureEmail)
			->setReplyTo($e['email'])
			->setContent(...ContactUi::getNewsletterEmail($e))
			->send();


	}

	public static function countByStructure(\structure\Structure $eStructure, \Search $search = new \Search()): int {

		self::applySearch($eStructure, $search);

		return Contact::model()
			->where('m1.structure', $eStructure)
			->count();

	}

	public static function getByStructure(\structure\Structure $eStructure, ?int $page = NULL, bool $withCustomer = FALSE, \Search $search = new \Search()): \Collection {

		$search->validateSort(['email', 'createdAt', 'lastSent', 'sent', 'delivered', 'opened', 'blocked'], 'email');

		self::applySearch($eStructure, $search);

		$selection = Contact::getSelection();

		if($withCustomer) {
			$selection['cCustomer'] = \selling\CustomerLib::delegateByContact($eStructure);
		}

		$number = ($page === NULL) ? NULL : 100;
		$position = ($page === NULL) ? NULL : $page * $number;

		return Contact::model()
			->select($selection)
			->where('m1.structure', $eStructure)
			->sort($search->buildSort([
				'createdAt' => fn($direction) => match($direction) {
					SORT_ASC => new \Sql('m1.createdAt'),
					SORT_DESC => new \Sql('m1.createdAt DESC')
				},
				'email' => fn($direction) => match($direction) {
					SORT_ASC => new \Sql('m1.email'),
					SORT_DESC => new \Sql('m1.email DESC')
				},
				'blocked' => fn($direction) => match($direction) {
					SORT_ASC => new \Sql('failed'),
					SORT_DESC => new \Sql('failed DESC')
				},
			]))
			->getCollection($position, $number);

	}

	/** Les clients d'un contact, que la liste lit avec lui (`getByStructure()`). */
	public static function fillCustomers(Contact $eContact): void {

		$eContact->expects(['id', 'structure']);

		Contact::model()
			->select([
				'email',
				'cCustomer' => \selling\CustomerLib::delegateByContact($eContact['structure'])
			])
			->get($eContact);

	}

	public static function getByEmails(\structure\Structure $eStructure, array $emails, bool $withCustomer): \Collection {

		self::applyExport();

		Contact::model()->whereEmail('IN', $emails);

		return self::getByStructure($eStructure, withCustomer: $withCustomer);

	}

	public static function getFromQuery(string $query, \structure\Structure $eStructure): \Collection {

		ContactLib::applyExport();

		return Contact::model()
			->select([
				'email',
				'cCustomer' => \selling\Customer::model()
					->select('firstName', 'lastName', 'name', 'destination', 'type')
					->whereStructure($eStructure)
					->delegateCollection('email', propertyParent: 'email')
			])
			->join(\selling\Customer::model(), 'm1.email = m2.email AND m1.structure = m2.structure', 'LEFT')
			->where('m1.structure', $eStructure)
			->or(
				fn() => $this->where('m1.email', 'LIKE', '%'.$query.'%'),
				fn() => $this->where('m2.name', 'LIKE', '%'.$query.'%'),
				if: $query !== ''
			)
			->group(new \Sql('m1.email'))
			->sort(new \Sql('m1.email ASC'))
			->getCollection();

	}

	public static function synchronizeCustomerStatus(\selling\Customer $eCustomer): void {

		$active = \selling\Customer::model()
			->whereStructure($eCustomer['structure'])
			->whereEmail($eCustomer['email'])
			->whereStatus(\selling\Customer::ACTIVE)
			->exists();

		Contact::model()
			->whereStructure($eCustomer['structure'])
			->whereEmail($eCustomer['email'])
			->update([
				'activeCustomer' => $active
			]);

	}

	public static function synchronizeCustomerEmail(\selling\Customer $eCustomer): void {

		$eCustomer->expects(['email', 'oldEmail']);

		if($eCustomer['email'] === $eCustomer['oldEmail']) {
			return;
		}

		// On désactive l'ancien contact
		if($eCustomer['oldEmail'] !== NULL) {

			self::deleteCustomer(new \selling\Customer([
				'structure' => $eCustomer['structure'],
				'email' => $eCustomer['oldEmail']
			]));

		}

		// On recrée un contact
		if($eCustomer['email'] !== NULL) {
			\mail\ContactLib::autoCreate($eCustomer['structure'], $eCustomer['email']);
		}

	}

	public static function deleteCustomer(\selling\Customer $eCustomer): void {

		$eCustomer->expects(['structure', 'email']);

		$exists = \selling\Customer::model()
			->whereStructure($eCustomer['structure'])
			->whereEmail($eCustomer['email'])
			->exists();

		if($exists === FALSE) {

			Contact::model()
				->whereStructure($eCustomer['structure'])
				->whereEmail($eCustomer['email'])
				->update([
					'active' => FALSE,
					'activeCustomer' => NULL
				]);

		}

	}

	public static function applySearch(\structure\Structure $eStructure, \Search $search): void {

		if($search->empty()) {
			return;
		}

		Contact::model()
			->where('m1.email', 'LIKE', '%'.$search->get('email').'%', if: $search->get('email'))
			->whereOptIn(FALSE, if: $search->get('optIn') === 'no');

		switch($search->get('newsletter')) {

			case 'yes' :
				Contact::model()
					->whereNewsletter(TRUE)
					->or(
						fn() => $this->whereOptIn(TRUE),
						fn() => $this->whereOptIn(NULL)
					);

				break;

			case 'no' :
				Contact::model()
					->or(
						fn() => $this->whereNewsletter(FALSE),
						fn() => $this->whereOptIn(FALSE)
					);
				break;

		}

		if($search->get('export')) {

			self::applyExport();

		}

		if($search->get('category')) {

			Contact::model()
				->join(\selling\Customer::model(), 'm1.email = m2.email AND m1.structure = m2.structure')
				->where('m2.type', $search->get('category'));

		}

		if($search->get('shop')->notEmpty()) {

			$emails = \selling\Sale::model()
            ->select([
					'customer' => ['email']
				])
            ->whereShop($search->get('shop'))
            ->wherePreparationStatus(\selling\Sale::DELIVERED)
            ->group('customer')
            ->getColumn('customer')
				->getColumn('email');

			Contact::model()->where('m1.email', 'IN', $emails);

		} else if($search->get('group')->notEmpty()) {

			Contact::model()
				->join(\selling\Customer::model(), 'm1.email = m2.email AND m1.structure = m2.structure')
				->where('JSON_CONTAINS(m2.groups, \''.(int)$search->get('group')['id'].'\')');

		} else if($search->get('period')) {

			$emails = \selling\Sale::model()
            ->select([
					'customer' => ['type', 'email']
				])
				->whereStructure($eStructure)
				->whereProfile('IN', [\selling\Sale::SALE_MARKET, \selling\Sale::SALE])
				->whereCustomer('!=', NULL)
			  	->whereDeliveredAt('>', new \Sql('NOW() - INTERVAL '.(int)$search->get('period').' MONTH'))
            ->wherePreparationStatus(\selling\Sale::DELIVERED)
            ->group('customer')
            ->getColumn('customer')
		  		->find(fn($eCustomer) => $eCustomer['type'] === \selling\Customer::PRIVATE)
		  		->getColumn('email');

			Contact::model()->whereEmail('IN', $emails);

		}

	}

	public static function applyExport(): void {

		Contact::model()
			->or(
				fn() => $this->whereOptIn(TRUE),
				fn() => $this->whereOptIn(NULL)
			)
			->whereActive(TRUE)
			->or(
				fn() => $this->whereActiveCustomer(TRUE),
				fn() => $this->whereActiveCustomer(NULL)
			);

	}

	public static function get(\structure\Structure $eStructure, string $email, bool $autoCreate = FALSE, ?\Closure $autoCreateCallback = NULL): Contact {

		$eContact = Contact::model()
			->select(Contact::getSelection())
			->whereStructure($eStructure)
			->whereEmail($email)
			->get();

		if($eContact->empty() and $autoCreate) {
			$eContact = self::autoCreate($eStructure, $email, $autoCreateCallback);
		}

		return $eContact;

	}

	/**
	 * Le contact à qui un e-mail portant exactement ce lien de désinscription a été envoyé, vide sinon. L'empreinte des
	 * liens a changé le 2026-10-21, et l'ancienne se calculait sans le secret : le lien d'un e-mail parti avant ne vaut
	 * que par cet envoi, jamais par son empreinte.
	 */
	public static function getByUnsubscribeLink(\structure\Structure $eStructure, string $checksum, ?string $input): Contact {

		if($input === NULL) {
			return new Contact();
		}

		// Jusqu'au 2026-10-14, l'adresse chiffrée partait telle quelle dans le lien : ses « + » reviennent en espaces
		$input = str_replace(' ', '+', $input);

		$email = \main\CryptLib::decrypt($input, 'mail');

		// Le chiffrement n'est pas signé : modifiée, l'adresse peut se déchiffrer en n'importe quelle suite d'octets
		if($email === NULL or \Filter::check('email', $email) === FALSE) {
			return new Contact();
		}

		$eContact = self::get($eStructure, $email);

		if($eContact->empty()) {
			return new Contact();
		}

		$link = '/optIn/'.$eStructure['id'].'/'.$checksum.'?input=';

		$isSent = Email::model()
			->whereContact($eContact)
			->where(
				'LOCATE('.Email::model()->format($link.urlencode($input)).', html) > 0 OR '.
				'LOCATE('.Email::model()->format($link.$input).', html) > 0'
			)
			->exists();

		return $isSent ? $eContact : new Contact();

	}

	public static function getByCustomer(\selling\Customer $eCustomer, bool $autoCreate = FALSE, ?\Closure $autoCreateCallback = NULL): Contact {

		$eCustomer->expects(['structure', 'email']);

		if($eCustomer['email'] === NULL) {
			return new Contact();
		}

		return self::get($eCustomer['structure'], $eCustomer['email'], $autoCreate, $autoCreateCallback);

	}

	public static function getByEmail(Email $eEmail, bool $autoCreate = FALSE, ?\Closure $autoCreateCallback = NULL): Contact {

		$eEmail->expects(['structure', 'to']);

		return self::get($eEmail['structure'], $eEmail['to'], $autoCreate, $autoCreateCallback);

	}

	public static function autoCreate(\structure\Structure $eStructure, string $email, ?\Closure $callback = NULL): Contact {

		$eContact = new Contact([
			'structure' => $eStructure,
			'email' => $email
		]);

		if($callback) {
			$callback($eContact);
		}

		Contact::model()
			->option('add-ignore')
			->insert($eContact);

		Contact::model()
			->select(ContactElement::getSelection())
			->whereStructure($eStructure)
			->whereEmail($email)
			->get($eContact);

		$customers = \selling\Customer::model()
			->select([
				'count' => new \Sql('COUNT(*)', 'int'),
				'countValid' => new \Sql('SUM(status = "'.\selling\Customer::ACTIVE.'")', 'int')
			])
			->whereStructure($eStructure)
			->whereEmail($email)
			->get();

		if($customers['count'] === 0) {

			if($eContact['activeCustomer'] !== NULL) {

				$eContact['activeCustomer'] = NULL;

				Contact::model()
					->select('activeCustomer')
					->update($eContact);

			}

		} else {

			if($customers['countValid'] > 0) {

				if($eContact['activeCustomer'] !== TRUE) {

					$eContact['activeCustomer'] = TRUE;

					Contact::model()
						->select('activeCustomer')
						->update($eContact);

				}

			} else {

				if($eContact['activeCustomer'] !== FALSE) {

					$eContact['activeCustomer'] = FALSE;

					Contact::model()
						->select('activeCustomer')
						->update($eContact);

				}

			}

		}

		return $eContact;

	}

	/**
	 * Ajoute les contacts que la structure n'a pas encore, et rend leur nombre. Une adresse déjà présente est ignorée, comme
	 * le formulaire l'annonce, et garde ses réglages.
	 */
	public static function createCollection(\Collection $c): int {

		// Sans create() : il n'ignore pas une adresse déjà présente, et lèverait sur la première
		return Contact::model()
			->option('add-ignore')
			->insert($c);

	}

	/**
	 * La réponse d'une personne dont rien ne prouve qu'elle détient l'adresse, tapée sur une page ouverte à tous.
	 *
	 * Un refus s'enregistre toujours. Un accord ne relève pas un refus déjà donné, sans quoi n'importe qui
	 * réabonnerait quelqu'un. L'appelant affiche la même confirmation dans les deux cas, pour ne pas apprendre
	 * qui s'est désabonné.
	 *
	 * @return bool FALSE si l'adresse avait refusé et que rien n'est écrit
	 */
	public static function registerOptIn(\structure\Structure $eStructure, string $email, bool $optIn): bool {

		if($optIn) {

			$eContact = self::get($eStructure, $email);

			if($eContact->notEmpty() and $eContact['optIn'] === FALSE) {
				return FALSE;
			}

		}

		self::updateOptInByEmail($eStructure, $email, $optIn);

		return TRUE;

	}

	/** Ce que porte le lien d'un e-mail envoyé à cette adresse. */
	public static function getOptInArguments(\structure\Structure $eStructure, string $email): array {
		return [
			'input' => \main\CryptLib::encrypt($email, 'mail'),
			'key' => self::getOptInKey($eStructure, $email),
		];
	}

	/**
	 * La preuve, dans le lien d'un e-mail, que ce lien a été envoyé à cette adresse.
	 *
	 * L'adresse chiffrée qui l'accompagne n'en est pas une : `CryptLib::encrypt()` ne s'authentifie pas, et le lien
	 * reçu par l'un se réécrit pour l'adresse d'un autre (`main\CryptSignatureTest`).
	 */
	public static function getOptInKey(\structure\Structure $eStructure, string $email): string {
		return \main\CryptLib::digest('mailOptIn:'.$eStructure['id'].':'.$email, 'mail');
	}

	public static function updateOptInByEmail(\structure\Structure $eStructure, string $email, bool $optIn): void {

		Contact::model()->beginTransaction();

			$eContact = self::get($eStructure, $email, autoCreate: $optIn);

			if($eContact->notEmpty()) {

				$eContact['optIn'] = $optIn;
				$eContact['newsletter'] = $optIn;

				Contact::model()
					->select('optIn', 'newsletter')
					->update($eContact);

			}

		Contact::model()->commit();

	}

	public static function updateOptIn(\user\User $eUser, array $contacts): void {

		Contact::model()->beginTransaction();

		foreach($contacts as $structure => $optIn) {

			Contact::model()
				->whereEmail($eUser['email'])
				->whereStructure($structure)
				->update([
					'optIn' => (bool)$optIn
				]);

		}

		Contact::model()->commit();

	}

	public static function updateEmailStatus(Email $eEmail): void {

		$eEmail->expects(['id', 'contact', 'campaign', 'status']);

		$eContact = $eEmail['contact'];

		if($eContact->empty()) {
			return;
		}

		Contact::model()->beginTransaction();

			switch($eEmail['status']) {

				case Email::SENT :
					Contact::model()->update($eContact, [
						'sent' => new \Sql('sent + 1'),
						'lastSent' => new \Sql('NOW()'),
						'lastEmail' => $eEmail
					]);
					break;

				case Email::DELIVERED :
					Contact::model()->update($eContact, [
						'delivered' => new \Sql('delivered + 1'),
						'lastDelivered' => new \Sql('NOW()')
					]);
					break;

				case Email::OPENED :
					Contact::model()->update($eContact, [
						'opened' => new \Sql('opened + 1'),
						'lastOpened' => new \Sql('NOW()')
					]);
					break;

				case Email::ERROR_SPAM :
					Contact::model()->update($eContact, [
						'spam' => new \Sql('spam + 1'),
						'lastSpam' => new \Sql('NOW()')
					]);
					break;

				case Email::ERROR_BOUNCE :
				case Email::ERROR_BLOCKED :
				case Email::ERROR_INVALID :
					Contact::model()->update($eContact, [
						'failed' => new \Sql('failed + 1'),
						'lastFailed' => new \Sql('NOW()')
					]);
					break;

			}

			if($eEmail['campaign']->notEmpty()) {
				\selling\CampaignLib::updateEmailStatus($eEmail);
			}

		Contact::model()->commit();

	}

	/**
	 * Le nombre d'éléments de chaque onglet de l'e-mailing.
	 */
	public static function getMailingCounts(\structure\Structure $eStructure, int $nContact): array {

		return [
			\structure\Member::CONTACT => $nContact,
			\structure\Member::CAMPAIGN => \selling\CampaignLib::countByStructure($eStructure)
		];

	}

}
?>

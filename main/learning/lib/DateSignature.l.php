<?php
namespace learning;

/**
 * L'émargement électronique d'une date en présentiel : une signature simple faite dans Ouvretaferme
 * (C. civ., art. 1367), qui se défend par les points de l'art. 14 des conditions générales de VIVEA
 * du 09/11/2026 : l'identité du signataire, l'heure de chaque signature, le lien entre la personne, sa
 * demi-journée et la feuille, l'intégrité, un journal d'audit complet (`DateSigningLogLib`), la
 * vérification par demi-journée et l'export de la feuille signée avec son journal.
 *
 * Une case de la feuille est une demi-journée d'un jour de séance en présentiel (`getSlots()`), celle
 * que la feuille papier fait signer (`DateLib::getHalfDays()`). Elle s'ouvre seule à l'heure de sa
 * séance et se signe jusqu'à sa fin ; après sa fin, la personne qui l'a manquée la signe encore en
 * rattrapage, à son heure réelle et marquée comme telle, tant que l'encadrement n'a pas clos
 * l'émargement (décidé le 2026-12-18). La clôture contresigne la feuille et la scelle par l'empreinte
 * de ses signatures (`getSealHash()`), imprimée en pied.
 *
 * Toute écriture tient le verrou de la date (`lock()`), relu dans sa transaction : deux signatures de
 * la même case, ou une signature et la clôture, ne passent jamais la même garde.
 */
class DateSignatureLib extends DateSignatureCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['strokes'];
	}

	/**
	 * Les cases de la feuille : une par demi-journée de chaque jour de séance en présentiel, dans l'ordre,
	 * avec l'heure où elle s'ouvre et celle où elle finit. Le matin d'une séance va de son début à sa fin,
	 * ou jusqu'à 13:00 quand elle se poursuit l'après-midi ; l'après-midi s'ouvre à son début s'il est
	 * passé midi, à 13:00 sinon. Deux séances de la même demi-journée réunissent leurs heures.
	 *
	 * @return array<string, array{day: string, half: string, startAt: string, endAt: string}> par clé `getSlotKey()`
	 */
	public static function getSlots(Date $eDate): array {

		$eDate->expects(['cDateSequence']);

		$slots = [];

		foreach($eDate['cDateSequence'] as $eDateSequence) {

			if($eDateSequence['mode'] !== DateSequence::ONSITE) {
				continue;
			}

			$day = $eDateSequence->getDay();
			$startAt = $eDateSequence['startAt'];
			$endAt = $eDateSequence['endAt'];
			$noon = $day.' 12:00:00';
			$afternoon = $day.' 13:00:00';

			$halves = [];

			if($startAt < $noon) {
				$halves[DateSignature::MORNING] = [$startAt, min($endAt, max($afternoon, $startAt))];
			}

			if(
				$endAt > $afternoon or
				$startAt >= $noon
			) {
				$halves[DateSignature::AFTERNOON] = [($startAt >= $noon) ? $startAt : $afternoon, $endAt];
			}

			foreach($halves as $half => [$halfStartAt, $halfEndAt]) {

				$key = DateSignature::getSlotKey($day, $half);

				$slots[$key] = [
					'day' => $day,
					'half' => $half,
					'startAt' => isset($slots[$key]) ? min($slots[$key]['startAt'], $halfStartAt) : $halfStartAt,
					'endAt' => isset($slots[$key]) ? max($slots[$key]['endAt'], $halfEndAt) : $halfEndAt,
				];

			}

		}

		uasort($slots, fn(array $slot1, array $slot2) => strcmp($slot1['startAt'], $slot2['startAt']));

		return $slots;

	}

	/**
	 * La case demandée par l'adresse quand la date l'a, sinon celle que l'écran regarde d'abord.
	 */
	public static function getRequestedKey(array $slots, ?string $slotKey): ?string {
		return ($slotKey !== NULL and isset($slots[$slotKey])) ? $slotKey : self::getCurrentKey($slots);
	}

	/**
	 * La case que l'écran regarde d'abord : celle qui est ouverte, sinon la prochaine, sinon la dernière.
	 */
	public static function getCurrentKey(array $slots): ?string {

		if($slots === []) {
			return NULL;
		}

		foreach($slots as $key => $slot) {

			if(DateSignature::isEnded($slot) === FALSE) {
				return $key;
			}

		}

		return array_key_last($slots);

	}

	/**
	 * Le nom en clair du compte qui fait un geste, que le journal et la contresignature copient.
	 */
	public static function getUserName(\user\User $eUser): string {

		$eUser->expects(['firstName', 'lastName']);

		return trim(($eUser['firstName'] === NULL) ? $eUser['lastName'] : $eUser['firstName'].' '.$eUser['lastName']);

	}

	public static function getByDate(Date $eDate): \Collection {

		return DateSignature::model()
			->select(DateSignature::getSelection())
			->whereDate($eDate)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	public static function existsByDate(Date $eDate): bool {

		return DateSignature::model()
			->whereDate($eDate)
			->exists();

	}

	public static function existsByDateEnrollment(DateEnrollment $eDateEnrollment): bool {

		return DateSignature::model()
			->whereDateEnrollment($eDateEnrollment)
			->exists();

	}

	/**
	 * Ce que l'écran de l'encadrement, la feuille signée et la page du stagiaire lisent : les cases sur la
	 * date (`slots`), la contresignature (`eDateSignatureCounter`), la première signature
	 * (`signingFirstAt`), et sur chaque inscription ses signatures par case (`signatures`).
	 */
	public static function fillByDate(Date $eDate, \Collection $cDateEnrollment): void {

		$eDate['slots'] = self::getSlots($eDate);
		$eDate['eDateSignatureCounter'] = new DateSignature();
		$eDate['signingFirstAt'] = NULL;

		$signatures = [];

		foreach(self::getByDate($eDate) as $eDateSignature) {

			if($eDate['signingFirstAt'] === NULL or $eDateSignature['signedAt'] < $eDate['signingFirstAt']) {
				$eDate['signingFirstAt'] = $eDateSignature['signedAt'];
			}

			if($eDateSignature->isCountersignature()) {
				$eDate['eDateSignatureCounter'] = $eDateSignature;
			} else {
				$signatures[$eDateSignature['dateEnrollment']['id']][DateSignature::getSlotKey($eDateSignature['day'], $eDateSignature['half'])] = $eDateSignature;
			}

		}

		foreach($cDateEnrollment as $eDateEnrollment) {
			$eDateEnrollment['signatures'] = $signatures[$eDateEnrollment['id']] ?? [];
		}

	}

	/**
	 * Les cases qu'une personne peut signer maintenant : celle qui est ouverte et celles déjà finies, en
	 * rattrapage, qu'elle n'a pas signées, tant que l'émargement n'est pas clos. `fillByDate()` d'abord.
	 *
	 * @return array<string, array> par clé `getSlotKey()`
	 */
	public static function getTodo(DateEnrollment $eDateEnrollment): array {

		$eDate = $eDateEnrollment['date'];
		$eDate->expects(['slots', 'signing', 'signingClosedAt']);

		if(
			$eDate->acceptSign() === FALSE or
			$eDateEnrollment['status'] !== DateEnrollment::CONFIRMED
		) {
			return [];
		}

		return array_filter(
			$eDate['slots'],
			fn(array $slot, string $key) => (DateSignature::isStarted($slot) and isset($eDateEnrollment['signatures'][$key]) === FALSE),
			ARRAY_FILTER_USE_BOTH
		);

	}

	/**
	 * Les cases que la page de l'inscription propose de signer (`signingTodo`), vides hors de l'émargement
	 * électronique ou sans lien de signature.
	 */
	public static function fillTodo(DateEnrollment $eDateEnrollment): void {

		$eDate = $eDateEnrollment['date'];

		if(
			$eDateEnrollment['signingToken'] === NULL or
			$eDate->acceptSign() === FALSE
		) {
			$eDateEnrollment['signingTodo'] = [];
			return;
		}

		self::fillByDate($eDate, new \Collection([$eDateEnrollment]));

		$eDateEnrollment['signingTodo'] = self::getTodo($eDateEnrollment);

	}

	/**
	 * La case que la page de signature ouvre : celle demandée si elle reste à signer, sinon celle qui est
	 * ouverte, sinon la première en rattrapage. NULL quand rien n'est à signer.
	 */
	public static function getTodoKey(array $todo, ?string $slotKey): ?string {

		if($slotKey !== NULL and isset($todo[$slotKey])) {
			return $slotKey;
		}

		foreach($todo as $key => $slot) {

			if(DateSignature::isOpen($slot)) {
				return $key;
			}

		}

		return array_key_first($todo);

	}

	/**
	 * Le verrou de la date, relu dans la transaction de l'appelant : son mode et sa clôture sont ceux que
	 * la garde juge. FALSE quand la date a disparu.
	 */
	public static function lock(Date $eDate): bool {
		return Date::model()->reloadForUpdate($eDate, ['signing', 'signingClosedAt', 'status', 'startAt']);
	}

	/**
	 * Ce qui ferme la signature d'une date tenue sous verrou (`Date::acceptSign()`) : un collègue l'a repassée à
	 * la feuille papier, ou l'émargement est clos.
	 */
	private static function failSign(Date $eDate): void {

		if($eDate->isSigningElectronic()) {
			DateSignature::fail('closed');
		} else {
			Date::fail('signingPaper');
		}

	}

	/**
	 * Le refus que lit la personne inscrite, avec les mots de sa page de signature rechargée
	 * (`Date::getSigningRefusal()`, `DateEnrollment::getSigningRefusal()`). `failSign()` garde des mots qui
	 * valent aussi pour l'encadrement, qui fait signer sur son appareil.
	 */
	public static function failSigner(string $refusal): void {

		match($refusal) {
			'canceled' => DateSignature::fail('signerCanceled'),
			'unconfirmed' => DateSignature::fail('signerUnconfirmed'),
			'paper' => DateSignature::fail('signerPaper'),
			'closed' => DateSignature::fail('closed'),
		};

	}

	/**
	 * La signature d'une case par la personne inscrite, ou pour elle sur l'appareil de l'encadrement
	 * (`DEVICE`, sa raison donnée). `$e` porte les traits construits par `build()`, ou aucun : le nom de la
	 * personne, qu'elle n'a pas tracé, tient lieu de signature. La case doit être commencée ; finie, la
	 * signature est un rattrapage. La présence se pointe d'office (`DateEnrollmentLib::attendBySignature()`).
	 */
	public static function sign(DateEnrollment $eDateEnrollment, DateSignature $e, string $day, string $half, string $via): void {

		$eDate = $eDateEnrollment['date'];
		$eDate->expects(['cDateSequence', 'minutes']);

		DateSignature::model()->beginTransaction();

			if(self::lock($eDate) === FALSE or $eDate->acceptSign() === FALSE) {
				DateSignature::model()->commit();
				self::failSign($eDate);
				return;
			}

			$eDateEnrollmentLocked = DateEnrollment::model()
				->select(['status', 'date'])
				->whereId($eDateEnrollment)
				->get();

			if(
				$eDateEnrollmentLocked->empty() or
				$eDateEnrollmentLocked['date']->is($eDate) === FALSE or
				$eDateEnrollmentLocked['status'] !== DateEnrollment::CONFIRMED
			) {
				DateSignature::model()->commit();
				DateSignature::fail('notConfirmed');
				return;
			}

			$slots = self::getSlots($eDate);
			$key = DateSignature::getSlotKey($day, $half);

			if(isset($slots[$key]) === FALSE or DateSignature::isStarted($slots[$key]) === FALSE) {
				DateSignature::model()->commit();
				DateSignature::fail('notOpen');
				return;
			}

			$cDateSignature = DateSignature::model()
				->select(['id', 'day', 'half', 'signedAt'])
				->whereDate($eDate)
				->whereDateEnrollment($eDateEnrollment)
				->getCollection();

			if($cDateSignature->find(fn(DateSignature $eDateSignature) => DateSignature::getSlotKey($eDateSignature['day'], $eDateSignature['half']) === $key)->notEmpty()) {
				DateSignature::model()->commit();
				DateSignature::fail('already');
				return;
			}

			$e['date'] = $eDate;
			$e['dateEnrollment'] = $eDateEnrollment;
			$e['day'] = $day;
			$e['half'] = $half;
			$e['name'] = mb_substr($eDateEnrollment->getSignerName(), 0, 200);
			$e['via'] = $via;
			$e['late'] = DateSignature::isEnded($slots[$key]);
			$e['signedBy'] = ($via === DateSignature::DEVICE) ? \user\ConnectionLib::getOnline() : new \user\User();
			$e['reason'] = ($via === DateSignature::DEVICE) ? $e['reason'] : NULL;
			$e['ip'] = DateSigningLogLib::getIp();
			$e['device'] = DateSigningLogLib::getDevice();
			$e['signedAt'] = \Clock::datetime();
			$e['hash'] = self::getHash($e);

			parent::create($e);

			DateSigningLogLib::add(
				$eDate,
				DateSigningLog::SIGN,
				($via === DateSignature::DEVICE) ? self::getUserName(\user\ConnectionLib::getOnline()) : $e['name'],
				$eDateEnrollment,
				self::getLogDetails($e)
			);

			$signedKeys = $cDateSignature->makeArray(fn(DateSignature $eDateSignature) => DateSignature::getSlotKey($eDateSignature['day'], $eDateSignature['half']));
			$signedKeys[] = $key;

			DateEnrollmentLib::attendBySignature($eDateEnrollment, $eDate, $slots, $signedKeys, $e['signedAt']);

		DateSignature::model()->commit();

	}

	/**
	 * Ce que le journal garde d'une signature, en clair et sans nom de personne : la case, la voie, le
	 * rattrapage, la forme de la signature, la raison et l'empreinte, en codes que
	 * `DateSigningLogUi::getExport()` traduit dans le journal en CSV.
	 */
	public static function getLogDetails(DateSignature $e): string {

		return implode('|', array_filter([
			$e['day'].' '.$e['half'],
			$e['via'],
			$e['late'] ? 'late' : NULL,
			$e->isTyped() ? 'typed' : 'drawn',
			'sha256:'.$e['hash'],
			// Le séparateur des codes ne passe pas dans la raison, qui se lirait sinon comme d'autres codes
			($e['reason'] !== NULL) ? 'reason:'.str_replace('|', '/', $e['reason']) : NULL,
		]));

	}

	/**
	 * La clôture : l'encadrement contresigne, l'émargement se ferme, les présences pointées par les
	 * signatures prennent son nom (`DateEnrollmentLib::attendByClosure()`), et la feuille se scelle par
	 * l'empreinte de toutes ses signatures, contresignature comprise.
	 */
	public static function close(Date $eDate, DateSignature $e): void {

		DateSignature::model()->beginTransaction();

			if(self::lock($eDate) === FALSE or $eDate->acceptSign() === FALSE) {
				DateSignature::model()->commit();
				self::failSign($eDate);
				return;
			}

			// La première séance reportée entre-temps n'a encore rien à clore
			if($eDate->acceptCloseSigning() === FALSE) {
				DateSignature::model()->commit();
				DateSignature::fail('notOpen');
				return;
			}

			$eUser = \user\ConnectionLib::getOnline();

			$e['date'] = $eDate;
			$e['dateEnrollment'] = new DateEnrollment();
			$e['day'] = NULL;
			$e['half'] = NULL;
			$e['name'] = mb_substr(self::getUserName($eUser), 0, 200);
			$e['via'] = DateSignature::SUPERVISOR;
			$e['late'] = FALSE;
			$e['reason'] = NULL;
			$e['signedBy'] = $eUser;
			$e['ip'] = DateSigningLogLib::getIp();
			$e['device'] = DateSigningLogLib::getDevice();
			$e['signedAt'] = \Clock::datetime();
			$e['hash'] = self::getHash($e);

			parent::create($e);

			$eDate['signingClosedAt'] = $e['signedAt'];
			$eDate['signingClosedBy'] = $eUser;
			$eDate['signingHash'] = self::getSealHash($eDate, self::getByDate($eDate));

			DateLib::updateSigning($eDate, ['signingClosedAt', 'signingClosedBy', 'signingHash']);

			$attended = DateEnrollmentLib::attendByClosure($eDate, $eUser, $e['signedAt']);

			DateSigningLogLib::add($eDate, DateSigningLog::CLOSE, $e['name'], details: 'attended:'.$attended.'|sha256:'.$eDate['signingHash']);

		DateSignature::model()->commit();

	}

	/**
	 * L'empreinte d'une signature, sur tout ce qui la compose et dans un ordre fixe : une case changée
	 * en base ne la reproduit plus.
	 */
	public static function getHash(DateSignature $e): string {

		return hash('sha256', json_encode([
			$e['date']['id'],
			$e['dateEnrollment']->empty() ? NULL : $e['dateEnrollment']['id'],
			$e['day'],
			$e['half'],
			$e['name'],
			$e['strokes'],
			$e['via'],
			$e['late'],
			$e['reason'],
			$e['signedBy']->empty() ? NULL : $e['signedBy']['id'],
			$e['ip'],
			$e['device'],
			$e['signedAt'],
		], JSON_UNESCAPED_UNICODE));

	}

	/**
	 * L'empreinte de la feuille signée : la date, sa clôture, et l'empreinte de chacune de ses
	 * signatures dans l'ordre de leur écriture. Une signature ajoutée, retirée ou modifiée la change.
	 */
	public static function getSealHash(Date $eDate, \Collection $cDateSignature): string {

		$signatures = [];

		foreach($cDateSignature as $eDateSignature) {
			$signatures[] = [$eDateSignature['id'], self::getHash($eDateSignature)];
		}

		return hash('sha256', json_encode([
			$eDate['id'],
			$eDate['signingClosedAt'],
			$eDate['signingClosedBy']->empty() ? NULL : $eDate['signingClosedBy']['id'],
			$signatures,
		]));

	}

	/**
	 * La feuille scellée se vérifie : chaque signature reproduit l'empreinte qu'elle porte, et l'ensemble
	 * celle de la clôture.
	 */
	public static function verify(Date $eDate, \Collection $cDateSignature): bool {

		$eDate->expects(['signingHash', 'signingClosedAt', 'signingClosedBy']);

		if($eDate['signingHash'] === NULL) {
			return FALSE;
		}

		foreach($cDateSignature as $eDateSignature) {

			if(self::getHash($eDateSignature) !== $eDateSignature['hash']) {
				return FALSE;
			}

		}

		return hash_equals($eDate['signingHash'], self::getSealHash($eDate, $cDateSignature));

	}

	/**
	 * Le nom tapé et le code donnés après le QR code de la salle désignent une personne confirmée de la
	 * date. Les échecs se comptent par poste (`\user\ThrottleLib`) : un code de quatre chiffres ne
	 * résiste pas à un balayage sans limite. Chaque essai prend sa place dans le compte avant
	 * d'être jugé, et une identification réussie la rend : des requêtes parallèles ne passent pas toutes
	 * sous le plafond avant que la première ne compte. Chaque essai entre au journal. Rend la personne,
	 * ou une inscription vide avec l'erreur posée.
	 */
	public static function identify(Date $eDate, string $name, string $code): DateEnrollment {

		if(\user\ThrottleLib::increment('learning-signing-ip', getIp(), self::WINDOW_IDENTIFY) > self::LIMIT_IDENTIFY_IP) {
			DateSignature::fail('identifyThrottled');
			return new DateEnrollment();
		}

		$eDateEnrollmentFound = new DateEnrollment();

		if(preg_match('/^[0-9]{4}$/', $code) === 1) {

			$cDateEnrollment = DateEnrollment::model()
				->select(DateEnrollment::getSelection())
				->whereDate($eDate)
				->whereStatus(DateEnrollment::CONFIRMED)
				->whereSigningCode($code)
				->getCollection();

			$wanted = self::normalizeName($name);

			foreach($cDateEnrollment as $eDateEnrollment) {

				$lastName = self::normalizeName($eDateEnrollment->getLastName());
				$firstName = self::normalizeName($eDateEnrollment->getFirstName() ?? '');

				if(
					$wanted !== '' and
					in_array($wanted, [$lastName, trim($firstName.' '.$lastName), trim($lastName.' '.$firstName)], TRUE)
				) {
					$eDateEnrollmentFound = $eDateEnrollment;
				}

			}

		}

		DateSignature::model()->beginTransaction();

			if(self::lock($eDate) === FALSE or $eDate->acceptSign() === FALSE) {
				DateSignature::model()->commit();
				self::failSigner($eDate->getSigningRefusal() ?? 'closed');
				return new DateEnrollment();
			}

			if($eDateEnrollmentFound->empty()) {
				DateSigningLogLib::add($eDate, DateSigningLog::IDENTIFY_FAILED, '?');
			} else {
				DateSigningLogLib::add($eDate, DateSigningLog::IDENTIFY, $eDateEnrollmentFound->getSignerName(), $eDateEnrollmentFound);
			}

		DateSignature::model()->commit();

		if($eDateEnrollmentFound->empty()) {
			DateSignature::fail('identify');
		} else {
			\user\ThrottleLib::increment('learning-signing-ip', getIp(), self::WINDOW_IDENTIFY, -1);
		}

		return $eDateEnrollmentFound;

	}

	// Vingt échecs par poste en un quart d'heure : une salle de trente personnes derrière un même accès,
	// qui se trompent une fois chacune ou presque, passe. Aucun plafond par date (décidé le 2026-12-18) :
	// un tiers qui l'atteindrait fermerait l'entrée par le QR code à toute la salle.
	const WINDOW_IDENTIFY = 900;
	const LIMIT_IDENTIFY_IP = 20;

	/**
	 * Sans casse, sans accent, sans ponctuation, les espaces réduits : « Lé-a  FAURE » vaut « lea faure ».
	 */
	public static function normalizeName(string $name): string {

		$name = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name);
		$name = preg_replace('/[^a-z0-9]+/', ' ', $name);

		return trim($name);

	}

	/**
	 * Le lien de signature de chaque personne confirmée part par e-mail, avec son code ; `$eDateEnrollment`
	 * borne l'envoi à une seule, qui doit être encore confirmée. Une personne sans adresse ne reçoit rien. Rend
	 * le nombre d'e-mails partis.
	 */
	public static function sendLinks(Date $eDate, DateEnrollment $eDateEnrollmentOnly = new DateEnrollment()): int {

		$eCommunity = \structure\CommunityLib::getByStructure($eDate['course']['community']);
		$eStructureCommunity = \structure\StructureLib::getById($eDate['course']['community']);

		// Les jetons se tirent sous le verrou de la date, que le passage en électronique tient aussi :
		// le courriel ne part qu'avec le jeton et le code écrits en base.
		DateSignature::model()->beginTransaction();

			if(self::lock($eDate) === FALSE or $eDate->acceptSign() === FALSE) {
				DateSignature::model()->commit();
				self::failSign($eDate);
				return 0;
			}

			$cDateEnrollment = DateEnrollmentLib::getConfirmedByDate($eDate);

			if($eDateEnrollmentOnly->notEmpty()) {

				$cDateEnrollment = $cDateEnrollment->find(fn(DateEnrollment $eDateEnrollment) => $eDateEnrollment->is($eDateEnrollmentOnly));

				if($cDateEnrollment->empty()) {
					DateSignature::model()->commit();
					DateSignature::fail('notConfirmed');
					return 0;
				}

			}

			DateEnrollmentLib::prepareSigning($cDateEnrollment);

			$mails = [];

			foreach($cDateEnrollment as $eDateEnrollment) {

				if($eDateEnrollment->getEmail() === NULL) {
					continue;
				}

				$eDateEnrollment['date'] = $eDate;

				$mails[] = [
					'to' => $eDateEnrollment->getEmail(),
					'content' => new DateSignatureUi()->getLinkMail($eDateEnrollment, $eCommunity, $eStructureCommunity),
				];

			}

			DateSigningLogLib::add(
				$eDate,
				DateSigningLog::MAIL,
				self::getUserName(\user\ConnectionLib::getOnline()),
				$eDateEnrollmentOnly,
				'mails:'.count($mails)
			);

		DateSignature::model()->commit();

		DateEnrollmentLib::send($mails);

		return count($mails);

	}

	/**
	 * Un téléchargement de la feuille signée (`pdf`) ou du journal (`csv`), noté au journal.
	 */
	public static function logExport(Date $eDate, string $format): void {

		DateSignature::model()->beginTransaction();

			if(self::lock($eDate)) {
				DateSigningLogLib::add($eDate, DateSigningLog::EXPORT, self::getUserName(\user\ConnectionLib::getOnline()), details: $format);
			}

		DateSignature::model()->commit();

	}

	public static function delete(DateSignature $e): void {
		throw new \Exception('A signature is never deleted alone');
	}

	public static function update(DateSignature $e, array $properties): void {
		throw new \Exception('A signature is never updated');
	}

	/**
	 * Les signatures et le journal des dates d'un réseau de `LearningSetting::$structuresAnonymized` finies
	 * depuis `LearningSetting::ANONYMIZE_YEARS` ans, dans la passe qui anonymise leurs inscriptions
	 * (`DateEnrollmentLib::anonymizeAll()`) : ils nomment chaque stagiaire. L'empreinte de la clôture reste
	 * sur la date, sans plus rien qui la reproduise. Rend le nombre de dates purgées.
	 */
	public static function purgeAnonymized(): int {

		if(LearningSetting::$structuresAnonymized === []) {
			return 0;
		}

		$existsSigningLog = new DateSigningLogModel()->whereDate(new \Sql('m1.id'))->existsSql();
		$existsSignature = new DateSignatureModel()->whereDate(new \Sql('m1.id'))->existsSql();

		$cDate = Date::model()
			->select(['id'])
			->whereEndAt('<', DateEnrollmentLib::getAnonymizedBefore())
			->whereCourse('IN', new CourseModel()
				->select('id')
				->whereCommunity('IN', LearningSetting::$structuresAnonymized)
				->getSql())
			->where('('.$existsSigningLog.' OR '.$existsSignature.')')
			->getCollection();

		$purged = 0;

		foreach($cDate as $eDate) {

			\structure\StructureLib::runIsolated('Purge des signatures, date #'.$eDate['id'], function() use($eDate, &$purged): void {

				DateSignature::model()->beginTransaction();
					self::deleteByDate($eDate);
				DateSignature::model()->commit();

				$purged++;

			});

		}

		return $purged;

	}

	/**
	 * Les signatures d'une date et le journal qui les cite, ensemble, à l'anonymisation de ses
	 * inscriptions et à elle seule : une date ou une formation qui a un journal ne s'efface pas
	 * (`DateLib::delete()`, `CourseLib::delete()`). Une écriture de masse, la seule que les signatures
	 * admettent.
	 */
	public static function deleteByDate(Date $eDate): void {

		DateSignature::model()
			->whereDate($eDate)
			->delete();

		DateSigningLogLib::deleteByDate($eDate);

	}

}
?>

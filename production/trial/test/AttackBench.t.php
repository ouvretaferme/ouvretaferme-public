<?php
namespace trial;

require_once __DIR__.'/../../../base/structure/test/AttackBenchFixture.php';

/**
 * Le banc d'attaque de `trial` (`structure\AttackBenchFixture`, qui dit ce que le banc joue et juge) : les routes
 * d'écriture d'un essai variétal, de ses variétés, de ses critères, de ses participants et de leurs photos.
 *
 * Un essai appartient à un groupe et non à une ferme : A est l'administrateur de F1, que le banc fait administrateur de
 * G7 le temps de la transaction, et dont il allume les essais ; B, l'administrateur de F2, n'est pas membre de G7.
 * Le participant fabriqué est A lui-même : la saisie appartient au compte qui participe, et B n'en a aucune.
 *
 * Les pages lisent l'essai par son identifiant, sauf la création et la recherche des espèces, qui lisent le groupe
 * posté (`community`) : l'attaque (b), `structure` à B, rejoue donc (a), et c'est la ligne de l'essai, ou le groupe
 * posté, qui juge.
 *
 * Lancement : dev/test package=trial file=AttackBench
 */
class AttackBenchTest extends \dev\TransactionTest {

	use \structure\AttackBenchFixture {
		getInput as getInputOfBench;
	}

	const PAGES = ['production/trial/page'];

	const MODULES = [Criterion::class, Participant::class, Photo::class, Trial::class, Variety::class];

	const UNCOVERED = [];

	/**
	 * Un essai se lance en préparation, se clôt lancé, se rouvre clos et se relance lancé ; la saisie, la photo, la
	 * case non cultivée et la fin de la saisie demandent une saisie commencée.
	 */
	const ELEMENTS = [
		'trial/trial:section' => 'trialOpen',
		'trial/trial:detail' => 'trialOpen',
		'trial/trial:export' => 'trialOpen',
		'trial/trial:remind' => 'trialOpen',
		'trial/photo:updateCorrect' => Photo::class,
		'trial/trial:doClose' => 'trialOpen',
		'trial/trial:doReopen' => 'trialClosed',
		'trial/trial:doRemind' => 'trialOpen',
		'trial/participant:doFinish' => 'participantStarted',
		'trial/participant:doUpdateNotGrown' => 'participantStarted',
		'trial/value:doSave' => 'participantStarted',
	];

	/**
	 * Ce que le panneau poste avec l'élément : la variété et la case de l'essai du participant, le fichier déposé avant
	 * la photo, et le compte invité, membre de G7.
	 */
	const INPUTS = [
		'trial/criterion:doCreate' => ['type' => Criterion::RATING, 'name' => 'Critère du banc'],
		'trial/criterion:doCreateProposed' => ['proposed' => ['yield']],
		'trial/criterion:doUpdate' => ['name' => 'Critère du banc corrigé'],
		'trial/variety:doCreate' => ['name' => 'Variété du banc'],
		'trial/variety:doUpdate' => ['name' => 'Variété du banc corrigée'],
		'trial/participant:doUpdateNotGrown' => ['variety' => 'varietyOfParticipant', 'notGrown' => 1],
		'trial/participant:doCorrectNotGrown' => ['variety' => 'varietyOfParticipant', 'notGrown' => 1],
		'trial/participant:doCreateCollection' => ['users' => 'userCandidate'],
		'trial/value:doSave' => ['participant' => 'participantOfRoute', 'variety' => 'varietyOfParticipant'],
		'trial/value:doCorrect' => ['participant' => 'participantOfRoute', 'variety' => 'varietyOfParticipant'],
		'trial/photo:doCreate' => ['variety' => 'varietyOfParticipant', 'criterion' => 'criterionPhoto', 'hash' => 'media', 'takenAt' => '2026-06-01'],
		'trial/photo:doCorrectCreate' => ['variety' => 'varietyOfParticipant', 'criterion' => 'criterionPhoto', 'hash' => 'media', 'takenAt' => '2026-06-01'],
		'trial/photo:doUpdate' => ['caption' => 'Photo du banc'],
		'trial/photo:doCorrectUpdate' => ['caption' => 'Photo du banc'],
		'trial/trial:doUpdateVarietyPositions' => ['positions' => '[]'],
		'trial/trial:doUpdateCriterionPositions' => ['positions' => '[]'],
		'trial/trial:doRemind' => ['subject' => 'Relance du banc', 'message' => 'Message du banc'],
		'trial/trial:section' => ['criterion' => 'criterionOfTrial'],
		'trial/trial:detail' => ['criterion' => 'criterionOfTrial', 'variety' => 'varietyOfTrial'],
		'trial/trial:/groupe/{id}/essais/{trial@int}' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/tableau' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/par-critere' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/par-participant' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/varietes' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/criteres' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/participants' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/reglages' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/saisie' => ['id' => 'communityOfA'],
		'trial/trial:/groupe/{id}/essais/{trial@int}/participants/{participant@int}' => ['id' => 'communityOfA', 'trial' => 'trialOfParticipant'],
		'trial/photo:create' => ['variety' => 'varietyOfParticipant', 'criterion' => 'criterionPhoto'],
		'trial/trial:queryPlant' => ['query' => 'tomate'],
		'trial/trial:queryVariety' => ['query' => 'noire'],
		'trial/funder:doCreate' => ['name' => 'Financeur du banc'],
		'trial/photo:/trial/photo/{hash}' => ['hash' => 'hashOfPhoto'],
	];

	/** Les routes `->post()` qui désignent l'essai ou le participant par leur champ. */
	const POSTS = [
		'trial/criterion:doCreate' => [Trial::class, 'trial'],
		'trial/criterion:doCreateProposed' => ['trialFruit', 'trial'],
		'trial/criterion:doUpdate' => [Criterion::class, 'id'],
		'trial/participant:doCreateCollection' => [Trial::class, 'trial'],
		'trial/photo:doCreate' => ['participantStarted', 'participant'],
		'trial/photo:doCorrectCreate' => ['participantOpen', 'participant'],
		'trial/trial:queryPlant' => ['communityOfA', 'community'],
		'trial/trial:queryVariety' => [Trial::class, 'trial'],
		'trial/funder:doCreate' => [Trial::class, 'id'],
	];

	const ATTACK_A_ONLY = [];

	const EXCEPTIONS = [
		'trial/public:/reseau/{fqn}/essais/{trial@int}' => 'page publique d\'un élément : l\'essai publié, que tout visiteur ouvre sans compte, refusé par une 404 hors d\'un essai coché public et publié du groupe de l\'adresse (Trial::acceptPublicRead(), communauté de l\'essai), Trial::acceptPublicRead() éprouvé par PresentationTest',
	];

	const OUTSIDE = [];

	const BREACHES = [];

	const UNJUDGED = [];

	private \structure\Structure $eStructureCommunity;

	private Participant $eParticipantLast;

	private Trial $eTrialLast;

	private Photo $ePhotoLast;

	/** Les fichiers que le banc pose sur le disque, que l'annulation de la transaction y laisse. */
	private array $files = [];

	public function setUp(): void {

		parent::setUp();

		$this->setUpAttackers();

		$this->eStructureCommunity = \structure\StructureLib::getById(\structure\FixtureLib::G7);

		// A administre G7 le temps de la transaction, comme l'acceptation d'une invitation l'écrit (`InviteLib`) : un
		// rôle et un statut ne se saisissent pas.
		\structure\MemberLib::create(new \structure\Member([
			'user' => \user\UserLib::getByEmail('decor.f1.admin@example.org'),
			'structure' => $this->eStructureCommunity,
			'role' => \structure\RoleLib::getOne($this->eStructureCommunity, 'admin'),
			'status' => \structure\Member::IN,
		]));

		\structure\FeatureLib::updateFeature($this->eStructureCommunity, 'hasCommunityTrial', TRUE);
		\structure\MemberLib::clearCache();

		$this->eParticipantLast = new Participant();
		$this->eTrialLast = new Trial();
		$this->ePhotoLast = new Photo();

	}

	public function tearDown(): void {

		parent::tearDown();

		foreach($this->files as $file) {
			@unlink($file);
		}

		\structure\MemberLib::clearCache();

	}

	protected function getTransactionModel(): \ModuleModel {
		return Trial::model();
	}

	public function testInventory(): void {
		$this->assertInventory();
	}

	public function testCriterion(): void {
		$this->attackModule(Criterion::class);
	}

	public function testParticipant(): void {
		$this->attackModule(Participant::class);
	}

	public function testPhoto(): void {
		$this->attackModule(Photo::class);
	}

	public function testTrial(): void {
		$this->attackModule(Trial::class);
	}

	public function testVariety(): void {
		$this->attackModule(Variety::class);
	}

	public function testPosts(): void {
		$this->attackPosts();
	}

	protected static function replaysReads(): bool {
		return TRUE;
	}

	/**
	 * Les écrans d'un essai et de la saisie, lus par l'essai ou le participant de l'adresse sous le groupe de l'adresse,
	 * la liste des essais du groupe, et le fichier d'une photo, lu par son hash (`PhotoLib::canReadFile()`).
	 */
	protected static function getGetRoutes(): array {

		return [
			'trial/trial:/groupe/{id}/essais' => ['communityOfA', 'id'],
			'trial/trial:/groupe/{id}/essais/{trial@int}' => ['trialOpen', 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/tableau' => ['trialOpen', 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/par-critere' => ['trialOpen', 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/par-participant' => ['trialOpen', 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/varietes' => [Trial::class, 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/criteres' => [Trial::class, 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/participants' => [Trial::class, 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/reglages' => [Trial::class, 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/saisie' => ['trialOpen', 'trial'],
			'trial/trial:/groupe/{id}/essais/{trial@int}/participants/{participant@int}' => ['participantOpen', 'participant'],
			'trial/criterion:create' => [Trial::class, 'trial'],
			'trial/participant:create' => [Trial::class, 'trial'],
			'trial/photo:create' => ['participantStarted', 'participant'],
			'trial/photo:/trial/photo/{hash}' => [Photo::class, 'hash'],
		];

	}

	protected static function getCreateRoutes(): array {

		return [
			'trial/trial:doCreate' => ['communityOfA', 'community'],
			'trial/variety:doCreate' => [Trial::class, 'trial'],
		];

	}

	protected function getInput(string $name, mixed $value): mixed {

		return match($value) {
			'communityOfA' => $this->eStructureCommunity['id'],
			'trialOfParticipant' => $this->eParticipantLast['trial']['id'],
			'criterionOfTrial' => CriterionLib::getByTrial($this->eTrialLast)->first()['id'],
			'varietyOfTrial' => VarietyLib::getByTrial($this->eTrialLast)->first()['id'],
			'participantOfRoute' => $this->eParticipantLast['id'],
			'varietyOfParticipant' => VarietyLib::getByTrial($this->eParticipantLast['trial'])->first()['id'],
			'criterionPhoto' => $this->getCriterionPhoto($this->eParticipantLast['trial'])['id'],
			'userCandidate' => [\user\UserLib::getByEmail('decor.g7.admin@example.org')['id']],
			'media' => $this->createMedia(),
			'hashOfPhoto' => $this->ePhotoLast['hash'],
			default => $this->getInputOfBench($name, $value),
		};

	}

	protected function createElement(string $element): \Element {

		$this->setWitness();

		return match($element) {
			'communityOfA' => $this->eStructureCommunity,
			Trial::class => $this->createTrialDraft(),
			'trialFruit' => $this->createTrialDraft('pomme'),
			'trialOpen' => $this->createTrialOpen(),
			'trialClosed' => $this->createTrialClosed(),
			Variety::class => VarietyLib::getByTrial($this->createTrialDraft())->first(),
			Criterion::class => $this->createCriterion($this->createTrialDraft(), 'Critère de A'),
			Participant::class, 'participantOpen' => $this->createParticipant(started: FALSE),
			'participantStarted' => $this->createParticipant(started: TRUE),
			Photo::class => $this->createPhoto(),
		};

	}

	private function setWitness(): void {

		\user\ConnectionLib::setOnline(\user\UserLib::getByEmail('decor.f1.admin@example.org'));
		\structure\MemberLib::clearCache();

	}

	/**
	 * Un essai neuf de G7, avec une variété et ses critères de naissance, comme le panneau de création le pose.
	 */
	// Un essai de pommes reçoit les critères proposés aux arbres fruitiers, qu'un essai de tomates n'a pas.
	private function createTrialDraft(string $plant = 'tomate'): Trial {

		$ePlant = \reference\PlantLib::search($plant, 1)->first();

		$eTrial = new Trial([
			'community' => $this->eStructureCommunity,
			'status' => Trial::DRAFT,
			'varieties' => 0,
			'criteria' => 0,
		]);

		$fw = new \FailWatch();

		$eTrial->build(TrialLib::getPropertiesCreate(), [
			'plant' => $ePlant['id'],
			'season' => \Clock::year(),
			'name' => 'Essai du banc '.uniqid(),
			'reminder' => 0,
		], new \PropertyList('create'));

		TrialLib::create($eTrial);

		$eVariety = new Variety([
			'trial' => TrialLib::getById($eTrial['id']),
		]);

		$eVariety->build(VarietyLib::getPropertiesCreate(), ['name' => 'Variété de A'], new \PropertyList('create'));

		VarietyLib::create($eVariety);

		$this->createCriterion($eTrial, 'Photo de A', Criterion::PHOTO);

		if($fw->ko()) {
			throw new \LogicException('essai du banc refusé : '.json_encode($fw->get()));
		}

		$this->eTrialLast = TrialLib::getById($eTrial['id']);

		return $this->eTrialLast;

	}

	private function createCriterion(Trial $eTrial, string $name, string $type = Criterion::RATING): Criterion {

		$fw = new \FailWatch();

		$eCriterion = new Criterion([
			'trial' => TrialLib::getById($eTrial['id']),
			'overall' => FALSE,
			'reference' => new \reference\PlantCriterion(),
		]);

		$eCriterion->build(CriterionLib::getPropertiesCreate(), ['type' => $type, 'name' => $name], new \PropertyList('create'));

		CriterionLib::create($eCriterion, new \Collection());

		if($fw->ko()) {
			throw new \LogicException('critère du banc refusé : '.json_encode($fw->get()));
		}

		return CriterionLib::getById($eCriterion['id']);

	}

	private function getCriterionPhoto(Trial $eTrial): Criterion {
		return CriterionLib::getByTrial($eTrial)->find(fn(Criterion $eCriterion) => $eCriterion['type'] === Criterion::PHOTO)->first();
	}

	/** Un essai lancé, auquel A participe : la liste des candidats est celle des membres de G7. */
	private function createTrialOpen(): Trial {

		$eTrial = $this->createTrialDraft();

		$fw = new \FailWatch();

		ParticipantLib::createCollection($eTrial, [\user\ConnectionLib::getOnline()['id']]);
		TrialLib::start(TrialLib::getById($eTrial['id']));

		if($fw->ko()) {
			throw new \LogicException('essai du banc non lancé : '.json_encode($fw->get()));
		}

		$this->eTrialLast = TrialLib::getById($eTrial['id']);

		return $this->eTrialLast;

	}

	private function createTrialClosed(): Trial {

		$eTrial = $this->createTrialOpen();

		TrialLib::close($eTrial);

		$this->eTrialLast = TrialLib::getById($eTrial['id']);

		return $this->eTrialLast;

	}

	private function createParticipant(bool $started): Participant {

		$eTrial = $this->createTrialOpen();

		$eParticipant = ParticipantLib::getByTrialAndUser($eTrial, \user\ConnectionLib::getOnline());

		if($started) {
			ParticipantLib::start($eParticipant);
		}

		$this->eParticipantLast = ParticipantLib::getById($eParticipant['id']);

		return $this->eParticipantLast;

	}

	private function createPhoto(): Photo {

		$eParticipant = $this->createParticipant(started: TRUE);

		$fw = new \FailWatch();

		$ePhoto = new Photo([
			'participant' => $eParticipant,
			'variety' => VarietyLib::getByTrial($eParticipant['trial'])->first(),
			'criterion' => $this->getCriterionPhoto($eParticipant['trial']),
		]);

		$ePhoto->build(PhotoLib::getPropertiesCreate(), ['hash' => $this->createMedia(), 'takenAt' => \Clock::date()], new \PropertyList('create'));

		PhotoLib::create($ePhoto);

		if($fw->ko()) {
			throw new \LogicException('photo du banc refusée : '.json_encode($fw->get()));
		}

		$this->ePhotoLast = PhotoLib::getById($ePhoto['id']);

		$this->writeFile($this->ePhotoLast['hash']);

		return $this->ePhotoLast;

	}

	/**
	 * L'original d'une photo sur le disque, que la route `/trial/photo/{hash}` sert au témoin : sans lui, elle refuserait
	 * tout le monde et le banc ne jugerait rien. Même forme que le décor des photos du forum (`forum\PhotoFixtureTest`).
	 */
	private function writeFile(string $hash): void {

		$file = \storage\DriverLib::directory().'/'.new PhotoFileUi()->getBasenameByHash($hash, NULL);

		if(is_dir(dirname($file)) === FALSE) {
			mkdir(dirname($file), 0777, TRUE);
		}

		$image = new \Imagick();
		$image->newImage(30, 20, 'white');
		$image->setImageFormat('png');
		$image->writeImage($file);

		$this->files[] = $file;

	}

	/**
	 * Un fichier tel que `/media/:put` l'enregistre pour A. Écrit sans build() : le dépôt d'un fichier n'a pas de
	 * formulaire, l'envoi pose la ligne lui-même (`MediaLib::send()`).
	 */
	private function createMedia(): string {

		$hash = substr('trialbanc'.bin2hex(random_bytes(8)), 0, 19).'j';

		$eMedia = new \media\Media([
			'user' => \user\UserLib::getByEmail('decor.f1.admin@example.org'),
			'type' => 'trial-photo',
			'hash' => $hash,
			'status' => \media\Media::ACTIVE,
		]);

		\media\Media::model()->insert($eMedia);

		return $hash;

	}

}
?>

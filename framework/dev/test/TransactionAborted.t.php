<?php
namespace dev;

/**
 * Un interblocage défait la transaction entière côté MySQL. Le code qui l'avale dans un `catch` et
 * continue ne doit rien pouvoir écrire de plus : sans le refus de `Database`, l'écriture suivante
 * partait en autocommit, et le geste était validé à moitié.
 *
 * L'interblocage est réel et non simulé par un déclencheur `SIGNAL 1213`, qui lève le même code sans
 * que MySQL défasse quoi que ce soit : seul un vrai fait apparaître l'autocommit. Il demande une
 * seconde connexion qui attend un verrou pendant que la première continue, donc une requête
 * asynchrone, que PDO ne sait pas faire : d'où `mysqli`. Elle modifie plus de lignes que la
 * connexion du cadriciel, pour que MySQL choisisse celle-ci comme victime.
 *
 * Lancement : dev/test package=dev file=TransactionAborted
 */
class TransactionAbortedTest extends \Test {

	/** Des entiers nus : `reference` ne porte aucune clé étrangère. */
	const REFERENCES = [999999993, 999999994, 999999995];

	const ACTION = 'dev.test.transactionAborted';

	public function setUp(): void {
		$this->clean();
	}

	public function finalize(): void {
		$this->clean();
	}

	/**
	 * La file vit dans la base commune, qu'aucune transaction ne couvre ici : les verrous du cas
	 * principal exigent des lignes validées, visibles de la seconde connexion.
	 */
	protected function clean(): void {

		foreach(
			\queue\Task::model()
				->select(['id'])
				->whereAction(self::ACTION)
				->getCollection()
			as $eTask
		) {
			\queue\TaskLib::delete($eTask);
		}

	}

	/**
	 * @return int[] Les ids des tâches, dans l'ordre de `REFERENCES`.
	 */
	protected function push(): array {

		foreach(self::REFERENCES as $reference) {

			\queue\TaskLib::upsert(new \queue\Task([
				'reference' => $reference,
				'action' => self::ACTION,
				'element' => NULL,
				'payload' => [],
				'status' => \queue\Task::PENDING,
				'tries' => 0,
				'runAt' => \queue\Task::model()->getDefaultValue('runAt')
			]));

		}

		return \queue\Task::model()
			->whereAction(self::ACTION)
			->sort(['reference' => SORT_ASC])
			->getColumn('id');

	}

	public function testSwallowedDeadlockRefusesWhatFollows(): void {

		[$first, $second, $third] = $this->push();

		\queue\Task::model()->beginTransaction();

			$this->writeTries($first, 1);

			$caught = $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 1));
			$this->assertDeadlock($caught);

			// Le geste continue comme si un catch avait avalé l'interblocage.
			$this->assertTrue($this->tryWriteTries($third, 9) instanceof \TransactionAbortedException, 'l\'écriture qui suit l\'interblocage passe');

			$caught = NULL;

			try {
				\queue\Task::model()->commit();
			} catch(\Throwable $e) {
				$caught = $e;
			}

			$this->assertTrue($caught instanceof \TransactionAbortedException, $caught === NULL ? 'commit() rend la main sur une transaction défaite' : get_class($caught));

		$this->assertFalse(\queue\Task::model()->inTransaction(), 'la pile reste ouverte');
		$this->assertEquals([0, 0, 0], $this->readTries(), 'une écriture du geste a été validée');

	}

	/** `rollBack()` ôte le refus : c'est le geste attendu de qui rattrape un interblocage pour rejouer. */
	public function testRollBackAllowsARetry(): void {

		[$first, $second, $third] = $this->push();

		\queue\Task::model()->beginTransaction();

			$this->writeTries($first, 1);
			$this->assertTrue($this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 1)) instanceof \DeadLockException, 'aucun interblocage');

		\queue\Task::model()->rollBack();

		\queue\Task::model()->beginTransaction();

			$this->writeTries($first, 1);
			$this->writeTries($third, 1);

		\queue\Task::model()->commit();

		$this->assertEquals([1, 0, 1], $this->readTries());

	}

	/** Une lecture verrouillante interbloquée lève la même exception qu'une écriture, et le refus suit de même. */
	public function testSwallowedLockingReadRefusesWhatFollows(): void {

		[$first, $second, $third] = $this->push();

		\queue\Task::model()->beginTransaction();

			$this->writeTries($first, 1);

			$caught = $this->deadlock($first, $second, $third, fn() => \queue\Task::model()->select(['tries'])->whereId($second)->getForUpdate());
			$this->assertDeadlock($caught);

			$this->assertTrue($this->tryWriteTries($third, 9) instanceof \TransactionAbortedException, 'l\'écriture qui suit l\'interblocage passe');

		\queue\Task::model()->rollBack();

		$this->assertEquals([0, 0, 0], $this->readTries(), 'une écriture du geste a été validée');

	}

	/**
	 * Une connexion perdue est remplacée par une neuve, qui n'a pas la transaction : le refus vaut
	 * pour elle aussi. L'horloge réglée vérifie que la reconnexion la reprend.
	 */
	public function testLostConnectionRefusesWhatFollows(): void {

		$this->setClock('2026-01-15 12:00:00');

		[$first, , $third] = $this->push();

		$database = \queue\Task::model()->pdo();
		$connection = (int)$database->selectUnique('SELECT CONNECTION_ID()');

		\queue\Task::model()->beginTransaction();

			$this->writeTries($first, 1);

			$mysqli = $this->connect();
			$mysqli->query('KILL '.$connection);
			$mysqli->close();

			$caught = $this->tryWriteTries($third, 9);
			$this->assertTrue($caught instanceof \LostServerException, $caught === NULL ? 'la connexion tuée écrit encore' : get_class($caught));

			$this->assertTrue($this->tryWriteTries($third, 9) instanceof \TransactionAbortedException, 'la connexion neuve écrit hors de la transaction');

		\queue\Task::model()->rollBack();

		$this->assertEquals(\Clock::timestamp(), (int)$database->selectUnique('SELECT UNIX_TIMESTAMP()'), 'la connexion neuve a perdu l\'horloge');
		$this->assertEquals([0, 0, 0], $this->readTries(), 'une écriture du geste a été validée');

	}

	/**
	 * Le lanceur rejoue la méthode qu'un vrai interblocage a défaite : la connexion que MySQL a vidée de sa
	 * transaction sert au second essai, et rien du premier ne reste en base.
	 */
	public function testTheRunnerReplaysTheMethod(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {

			$this->writeTries($first, 7);

			if($try > 1) {
				return;
			}

			$caught = $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));

			if($caught !== NULL) {
				throw $caught;
			}

		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ni le premier essai ni le second ne laisse une écriture');

	}

	/**
	 * Le code éprouvé rattrape l'interblocage et annule sa transaction. MySQL a aussi défait le décor du test : le
	 * premier essai s'arrête là, sans juger la base vidée, et la méthode se rejoue.
	 */
	public function testTheRunnerReplaysTheMethodWhoseCodeRolledBack(): void {

		[$first, $second, $third] = $this->push();

		$isJudged = [];

		$probe = $this->playProbe(function(int $try) use($first, $second, $third, &$isJudged) {

			$this->writeTries($first, 7);

			\queue\Task::model()->beginTransaction();

				if($try === 1) {
					$this->assertTrue($this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)) instanceof \DeadLockException, 'aucun interblocage');
				}

			\queue\Task::model()->rollBack();

			$isJudged[] = $try;

		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals([2], $isJudged, 'le premier essai s\'arrête à l\'annulation');
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ni le premier essai ni le second ne laisse une écriture');

	}

	/** Le code éprouvé rattrape l'interblocage et valide quand même : sa validation arrête le premier essai. */
	public function testTheRunnerReplaysTheMethodWhoseCodeCommitted(): void {

		[$first, $second, $third] = $this->push();

		$isJudged = [];

		$probe = $this->playProbe(function(int $try) use($first, $second, $third, &$isJudged) {

			\queue\Task::model()->beginTransaction();

				$this->writeTries($first, 7);

				if($try === 1) {
					$this->assertTrue($this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)) instanceof \DeadLockException, 'aucun interblocage');
				}

			\queue\Task::model()->commit();

			$isJudged[] = $try;

		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals([2], $isJudged, 'le premier essai s\'arrête à la validation');
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ni le premier essai ni le second ne laisse une écriture');

	}

	/** Le code éprouvé rattrape l'interblocage et écrit encore : le refus de cette écriture porte sa cause. */
	public function testTheRunnerReplaysTheMethodWhoseCodeWentOn(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {

			\queue\Task::model()->beginTransaction();

				$this->writeTries($first, 7);

				if($try === 1) {
					$this->assertTrue($this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)) instanceof \DeadLockException, 'aucun interblocage');
				}

				$this->writeTries($third, 7);

			\queue\Task::model()->commit();

		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals(0, $probe->getKo());
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ni le premier essai ni le second ne laisse une écriture');

	}

	/**
	 * Une classe remet souvent ses réglages dans tearDown() avant d'annuler, et il arrive qu'elle lise la base pour le
	 * faire. La connexion refuse toute requête tant que la transaction interbloquée n'est pas annulée.
	 */
	public function testTheRunnerReplaysAClassThatReadsInItsTearDown(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {

			$this->writeTries($first, 7);

			if($try === 1) {
				throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
			}

		}, fn() => \queue\Task::model()->whereId($first)->count());

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals([], $probe->getFailures(), 'la fin du premier essai ne lève pas');
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** Un interblocage à chaque rejeu fait échouer la méthode, et elle seule : la suivante trouve la transaction refermée. */
	public function testARepeatedDeadlockFailsTheMethodAlone(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function() use($first, $second, $third) {
			$this->writeTries($first, 7);
			throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
		}, fn() => \queue\Task::model()->whereId($first)->count());

		$this->assertEquals(1 + count(TestLib::DEADLOCK_WAITS), $probe->tries);
		$this->assertEquals(1, $probe->getKo(), 'l\'interblocage est le seul échec : '.count($probe->getFailures()));
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** Une méthode qui a fermé la transaction du test défait ses écritures dans tearDown(), hors de toute transaction. */
	public function testADeadlockKeepsWhatAClosedTestCleansByHand(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function() use($first, $second, $third) {

			\queue\Task::model()->closeTestTransaction();
			$this->writeTries($third, 7);

			\queue\Task::model()->beginTransaction();
			$this->writeTries($first, 7);

			throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));

		}, fn() => $this->writeTries($third, 0));

		$this->assertEquals(1, $probe->tries, 'ce que la méthode a validé interdit de la rejouer');
		$this->assertEquals([0, 0, 0], $this->readTries(), 'le ménage de tearDown() reste en base');

	}

	/** Ce que tearDown() écrit après un interblocage s'annule avec le reste : la transaction du test est rouverte avant lui. */
	public function testADeadlockKeepsTheTearDownInsideTheTransaction(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {

			$this->writeTries($first, 7);

			if($try === 1) {
				throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
			}

		}, fn() => $this->writeTries($third, 9));

		$this->assertEquals(2, $probe->tries);
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ce que tearDown() écrit reste en base');

	}

	/** Le code éprouvé a annulé avant de rendre son erreur : la pile est à zéro, et tearDown() écrit encore sous la transaction du test. */
	public function testTheTearDownStaysInsideTheTransactionAfterTheCodeRolledBack(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try, TransactionAbortedProbe $probe) use($first, $second, $third) {
			$this->writeTries($first, 7);
			$probe->judge($this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7))));
		}, fn() => $this->writeTries($third, 9));

		$this->assertEquals(2, $probe->tries);
		$this->assertEquals([0, 0, 0], $this->readTries(), 'ce que tearDown() écrit reste en base');

	}

	/** Un échec ordinaire laisse à tearDown() ce que la méthode a écrit, qu'il lit pour ranger ce qui vit hors de la base. */
	public function testAnotherFailureLeavesTheTransactionToTheTearDown(): void {

		[$first] = $this->push();
		$tries = NULL;

		$this->playProbe(function() use($first) {
			$this->writeTries($first, 7);
			throw new \Exception('Échec voulu');
		}, function() use($first, &$tries) {
			$tries = \queue\Task::model()->whereId($first)->getValue('tries');
		});

		$this->assertEquals(7, $tries);

	}

	/** tearDown() est lui-même la victime : la méthode échoue, et la suivante trouve la transaction refermée. */
	public function testADeadlockInTearDownFailsTheMethodAlone(): void {

		[$first, $second, $third] = $this->push();
		$ends = 0;

		$probe = $this->playProbe(fn() => $this->writeTries($first, 7), function() use(&$ends, $first, $second, $third) {
			if(++$ends === 1) {
				throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
			}
		});

		$this->assertEquals([1, 2, 1], [$probe->tries, $ends, $probe->getKo()], 'la méthode une fois, tearDown() deux, et un échec');
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** La connexion refuse alors tout jusqu'à l'annulation, tearDown() de la classe mère compris : playProbe() la veut fermée. */
	public function testASecondDeadlockInTearDownStillClosesTheTransaction(): void {

		[$first, $second, $third] = $this->push();
		$ends = 0;

		$probe = $this->playProbe(fn() => NULL, function() use(&$ends, $first, $second, $third) {
			$ends++;
			$this->writeTries($first, 7);
			throw $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
		});

		$this->assertEquals([1, 2, 2], [$probe->tries, $ends, $probe->getKo()], 'la méthode une fois, tearDown() deux, et un échec par tearDown()');
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** Un tearDown() avale l'interblocage puis lève autre chose : la connexion refuse encore tout, et il se rejoue. */
	public function testAnErrorAfterADeadlockSwallowedInTearDownStillClosesTheTransaction(): void {

		[$first, $second, $third] = $this->push();
		$ends = 0;

		$probe = $this->playProbe(fn() => $this->writeTries($first, 7), function() use(&$ends, $first, $second, $third) {
			if(++$ends === 1) {
				$this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));
				throw new \Exception('Réponse du produit, voulue');
			}
		});

		$this->assertEquals([1, 2, 1], [$probe->tries, $ends, $probe->getKo()], 'la méthode une fois, tearDown() deux, et un échec');
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** Le code éprouvé avale l'interblocage et répond par une erreur : l'échec de la méthode qui la juge ne dit rien de lui. */
	public function testAFailureAfterASwallowedDeadlockIsReplayed(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try, TransactionAbortedProbe $probe) use($first, $second, $third) {
			$this->writeTries($first, 7);
			$probe->judge($this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7))));
		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals([], $probe->getFailures());
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** La méthode bute sur la réponse vide au lieu de la juger, ou s'écarte faute d'y trouver son cas. */
	public function testAnErrorAfterASwallowedDeadlockIsReplayed(): void {

		foreach([new \TypeError('Réponse vide, voulu'), new NotApplicableException('Cas absent, voulu')] as $error) {

			[$first, $second, $third] = $this->push();

			$probe = $this->playProbe(function(int $try) use($first, $second, $third, $error) {

				$this->writeTries($first, 7);

				if($this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7))) === FALSE) {
					throw $error;
				}

			});

			$this->assertEquals([2, []], [$probe->tries, $probe->getFailures()], $error::class);
			$this->assertEquals([0, 0, 0], $this->readTries());

			$this->clean();

		}

	}

	/** Une méthode qui joue plusieurs cas ferme la transaction entre deux, et l'interblocage que le premier a avalé partirait avec elle. */
	public function testAMethodThatClosesAfterASwallowedDeadlockIsReplayed(): void {

		$closings = [
			'tearDown() puis setUp()' => function(TransactionAbortedProbe $probe): void {
				$probe->tearDown();
				$probe->setUp();
			},
			'outsideTestTransaction()' => fn(TransactionAbortedProbe $probe) => $probe->playOutside(),
		];

		foreach($closings as $case => $close) {

			[$first, $second, $third] = $this->push();

			$probe = $this->playProbe(function(int $try, TransactionAbortedProbe $probe) use($first, $second, $third, $close) {
				$this->writeTries($first, 7);
				$this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)));
				$close($probe);
			});

			$this->assertEquals([2, []], [$probe->tries, $probe->getFailures()], $case);
			$this->assertEquals([0, 0, 0], $this->readTries(), $case);

			$this->clean();

		}

	}

	/** Un compteur de requêtes lu par `pdo()->query()` échappe au refus de la connexion, qui se dit alors hors de toute transaction. */
	public function testARawQueryAfterASwallowedDeadlockIsReplayed(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {
			$this->writeTries($first, 7);
			$this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)));
			\queue\Task::model()->pdo()->query('SHOW SESSION STATUS LIKE "Com_select"')->fetchAll();
		});

		$this->assertEquals([2, []], [$probe->tries, $probe->getFailures()]);
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** L'échec d'avant l'interblocage vient du code : un rejeu l'effacerait. */
	public function testAFailureBeforeASwallowedDeadlockStands(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try, TransactionAbortedProbe $probe) use($first, $second, $third) {
			$probe->judge(FALSE);
			$this->writeTries($first, 7);
			$probe->judge($this->answer(fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7))));
		});

		$this->assertEquals([1, 2], [$probe->tries, $probe->getKo()], 'un seul essai, l\'échec puis l\'interblocage');
		$this->assertEquals('jugé par la sonde', $probe->getFailures()[0]['message']);

	}

	/** Une méthode qui finit sans rien voir a joué sa fin sur une base vidée. */
	public function testAMethodThatEndsAfterASwallowedDeadlockIsReplayed(): void {

		[$first, $second, $third] = $this->push();

		$probe = $this->playProbe(function(int $try) use($first, $second, $third) {
			$this->writeTries($first, 7);
			$this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)));
		});

		$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
		$this->assertEquals([], $probe->getFailures());
		$this->assertEquals([0, 0, 0], $this->readTries());

	}

	/** Le code éprouvé avale l'interblocage : les fichiers du premier essai partent avant le second. */
	public function testTheFilesOfASwallowedDeadlockLeaveBeforeTheReplay(): void {

		$this->playInStorage(function(\Closure $getFiles) {

			[$first, $second, $third] = $this->push();
			$seen = [];

			$probe = $this->playProbe(function(int $try) use($first, $second, $third, $getFiles, &$seen) {

				$seen[] = $getFiles();

				$this->writeTries($first, 7);
				\storage\DriverLib::sendBinary('contenu', 'avant-'.$try);
				$this->answer($try > 1 ? NULL : fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)));
				\storage\DriverLib::sendBinary('contenu', 'apres-'.$try);

				$seen[] = $getFiles();

			});

			$this->assertEquals(2, $probe->tries, 'la méthode se joue deux fois');
			$this->assertEquals([[], ['apres-1', 'avant-1'], [], ['apres-2', 'avant-2']], $seen, 'chaque essai part sans fichier et en dépose deux');
			$this->assertEquals([], $getFiles());

		});

	}

	/** Avalé dans le tearDown() d'une classe, il arrête celui de `TransactionTest` avant le ménage : le second passage retire les fichiers. */
	public function testTheFilesLeaveAfterADeadlockSwallowedInTearDown(): void {

		$this->playInStorage(function(\Closure $getFiles) {

			[$first, $second, $third] = $this->push();
			$ends = [];

			$probe = $this->playProbe(function() use($first) {
				$this->writeTries($first, 7);
				\storage\DriverLib::sendBinary('contenu', 'depose');
			}, function() use($first, $second, $third, $getFiles, &$ends) {

				$ends[] = $getFiles();

				if(count($ends) === 1) {
					$this->answer(fn() => $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7)));
				}

			});

			$this->assertEquals([1, 1], [$probe->tries, $probe->getKo()], 'la méthode se joue une fois, et échoue');
			$this->assertEquals([['depose'], ['depose']], $ends, 'tearDown() se joue deux fois, le fichier encore là');
			$this->assertEquals([], $getFiles());

		});

	}

	/** Une méthode qui provoque l'interblocage pour l'éprouver renouvelle la transaction, et ne se rejoue pas. */
	public function testAnExpectedDeadlockIsNotReplayed(): void {

		[$first, $second, $third] = $this->push();
		$tries = NULL;

		$probe = $this->playProbe(function(int $try, TransactionAbortedProbe $probe) use($first, $second, $third, &$tries) {

			$this->writeTries($first, 7);

			$caught = $this->deadlock($first, $second, $third, fn() => $this->writeTries($second, 7));

			$probe->recoverFromDeadlock();
			$probe->judge($caught instanceof \DeadLockException);

			$tries = \queue\Task::model()->whereId($first)->getValue('tries');

		});

		$this->assertEquals([1, 0], [$probe->tries, $probe->getKo()]);
		$this->assertEquals(0, $tries, 'la suite se joue sur la transaction neuve');

	}

	/** L'interblocage sort sous la classe du cadriciel, et la cause que MySQL a donnée reste lisible derrière elle. */
	private function assertDeadlock(?\Throwable $caught): void {
		$this->assertTrue($caught instanceof \DeadLockException, $caught === NULL ? 'aucun interblocage' : get_class($caught));
		$this->assertEquals(1213, $caught?->getPrevious()?->errorInfo[1] ?? NULL, 'la cause se perd');
	}

	/**
	 * Le chemin d'une route de l'API : le Lib annule et relance ce qu'il reçoit, et la route répond par une erreur.
	 *
	 * @return bool Si le geste a été validé
	 */
	private function answer(?\Closure $deadlock): bool {

		try {

			\queue\Task::model()->beginTransaction();

			try {

				if($deadlock !== NULL) {
					throw $deadlock();
				}

				\queue\Task::model()->commit();

			} catch(\Throwable $e) {
				\queue\Task::model()->rollBack();
				throw $e;
			}

			return TRUE;

		} catch(\Throwable) {
			return FALSE;
		}

	}

	/** Le cas sur un stockage qui lui est propre. Il reçoit de quoi en lire les fichiers, dans l'ordre alphabétique. */
	private function playInStorage(\Closure $case): void {

		$basePath = \storage\StorageSetting::$basePath;
		$directory = sys_get_temp_dir().'/otf-test-transaction-aborted-'.bin2hex(random_bytes(8));

		mkdir($directory, 0700);

		\storage\StorageSetting::$basePath = $directory;

		try {
			$case(fn(): array => array_map(basename(...), glob($directory.'/*')));
		} finally {
			\storage\StorageSetting::$basePath = $basePath;
			remove_tree($directory);
		}

	}

	private function playProbe(\Closure $gesture, ?\Closure $end = NULL): TransactionAbortedProbe {

		$probe = new TransactionAbortedProbe($gesture, $end);
		$counters = TestLib::getCounters();

		// Les interblocages voulus ici n'entrent pas au journal du poste
		TestLib::$deadlockLog = '/dev/null';

		ob_start();

		try {
			new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe');
		} finally {
			ob_end_clean();
			TestLib::$deadlockLog = NULL;
			TestLib::setCounters($counters);
		}

		$this->assertFalse(\queue\Task::model()->inTransaction(), 'l\'essai laisse sa transaction ouverte à la méthode suivante');

		// Refermée ici, sans quoi la connexion refuserait le clean() du setUp() suivant, et la suite de la classe échouerait
		\queue\Task::model()->closeTestTransaction();

		return $probe;

	}

	/**
	 * La seconde connexion verrouille `$second` et `$third`, puis attend `$first`, que tient la
	 * connexion du cadriciel ; celle-ci demande alors `$second` par `$victim`, et MySQL la défait.
	 *
	 * @return ?\Throwable Ce que la connexion du cadriciel a reçu.
	 */
	protected function deadlock(int $first, int $second, int $third, \Closure $victim): ?\Throwable {

		$mysqli = $this->connect();

		$mysqli->query('START TRANSACTION');
		$mysqli->query('UPDATE '.$this->getTable().' SET tries = 5 WHERE id IN ('.$second.', '.$third.')');
		$mysqli->query('UPDATE '.$this->getTable().' SET tries = 5 WHERE id = '.$first, MYSQLI_ASYNC);

		// Le temps que la requête asynchrone arrive au serveur et se mette en attente du verrou.
		usleep(300000);

		$caught = NULL;

		try {
			$victim();
		} catch(\Throwable $e) {
			$caught = $e;
		}

		$mysqli->reap_async_query();
		$mysqli->query('ROLLBACK');
		$mysqli->close();

		return $caught;

	}

	protected function connect(): \mysqli {

		$mTask = \queue\Task::model();
		$database = $mTask->pdo();

		return new \mysqli($database->getParam('host'), $database->getParam('login'), $database->getParam('password'), $mTask->getDatabase(), (int)$database->getParam('port'));

	}

	protected function writeTries(int $id, int $tries): void {
		// Sans TaskLib ni build() : seul compte le verrou de ligne que prend l'UPDATE, et `tries` n'a
		// aucune règle que build() vérifierait.
		\queue\Task::model()->pdo()->exec('UPDATE '.$this->getTable().' SET tries = '.$tries.' WHERE id = '.$id);
	}

	protected function tryWriteTries(int $id, int $tries): ?\Throwable {

		try {
			$this->writeTries($id, $tries);
			return NULL;
		} catch(\Throwable $e) {
			return $e;
		}

	}

	/** Relu d'une connexion neuve : seul ce qui est validé compte. */
	protected function readTries(): array {

		$database = new \Database('queue');

		$rs = $database->select('SELECT tries FROM '.$this->getTable().' WHERE action = '.$database->quote(self::ACTION).' ORDER BY reference');
		$tries = array_map(intval(...), $rs->fetchAll(\PDO::FETCH_COLUMN));
		$rs->closeCursor();

		return $tries;

	}

	protected function getTable(): string {

		$mTask = \queue\Task::model();

		return '`'.$mTask->getDatabase().'`.`'.$mTask->getTable().'`';

	}

}

/** La méthode que le lanceur joue hors de la passe, dans une transaction de test. */
class TransactionAbortedProbe extends TransactionTest {

	public int $tries = 0;

	public function __construct(
		private readonly \Closure $gesture,
		private readonly ?\Closure $end = NULL,
	) {
	}

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	public function tearDown(): void {

		if($this->end !== NULL) {
			($this->end)();
		}

		parent::tearDown();

	}

	public function testProbe(): void {
		($this->gesture)(++$this->tries, $this);
	}

	public function playOutside(): void {
		$this->outsideTestTransaction(fn() => NULL);
	}

	public function judge(bool $isRight): void {
		$this->assertTrue($isRight, 'jugé par la sonde');
	}

}
?>

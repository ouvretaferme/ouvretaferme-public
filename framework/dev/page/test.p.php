<?php

/**
 * Run test pages
 *
 */
new Page()
	->cli('index', function($data) {

		// Un test qui rejoue des routes en processus passe assertCli(), PHP_SAPI valant cli : la passe se relancerait
		// entière dans sa transaction, sur la base de dev partagée. Une exception, et non exit(), rend la main au test.
		if(\dev\TestLib::$running !== NULL) {
			throw new Exception('dev/test replayed inside '.\dev\TestLib::$running.': a pass does not start inside another one');
		}

		\dev\TestLib::addReset(fn() => \Clock::reset(), \dev\TestLib::FILE);
		\dev\TestLib::addRequestReset();
		\dev\TestLib::addReset(fn() => \session\SessionLib::reset(), \dev\TestLib::FILE);
		\dev\TestLib::addReset(fn() => \Clock::reset(), \dev\TestLib::METHOD);

		// Ignoré, un argument mal nommé jouerait une autre passe que celle demandée, et son vert ne dirait rien d'elle
		foreach($_GET as $name => $value) {

			if(in_array($name, ['package', 'file', 'method', 'jobs', 'diff', 'strict', 'summary', 'counters'], TRUE) === FALSE) {
				echo "Error: Unknown argument '".$name."' (type /dev/test:help)\n";
				exit(2);
			}

			if(is_array($value)) {
				echo "Error: ".$name." is given several times, its values are separated by commas\n";
				exit(2);
			}

		}

		$selectedFile = GET('file', 'string', '*');
		$selectedPackage = GET('package', 'string', '*');
		$selectedMethod = GET('method');
		$jobs = GET('jobs', 'int', 1);
		$counters = GET('counters');
		$diff = GET('diff');

		\dev\TestLib::$summary = GET('summary', 'bool', stream_isatty(STDOUT) === FALSE);

		// Un refus sort en code 2, aucun test n'ayant tourné, et jamais par une exception : elle sortirait
		// en code 255, celui d'une passe arrêtée sans verdict, et non d'une passe qui n'a pas commencé.
		if($jobs < 1) {
			echo "Error: jobs must be a positive number\n";
			exit(2);
		}

		if($jobs > 1 and $selectedFile !== \dev\TestJobLib::PATTERN) {
			echo "Error: jobs only runs with file='".\dev\TestJobLib::PATTERN."', the other tests write in the database\n";
			exit(2);
		}

		if($jobs > 1 and $selectedMethod !== '') {
			echo "Error: method runs in a single process, without jobs\n";
			exit(2);
		}

		if($selectedPackage === '*') {

			$packages = [];

			foreach(Package::getList() as $package => $app) {
				$packages[] = new ReflectionPackage($package, $app);
			}

		} else if(Package::exists($selectedPackage)) {
			$packages = [new ReflectionPackage($selectedPackage, Package::getApp($selectedPackage))];
		} else {
			echo "Error: Package '".$selectedPackage."' does not exist\n";
			exit(2);
		}

		foreach($packages as $package) {

			if($package->exists() === FALSE) {
				echo "Error: Package '".$package->getPackageName()."' does not exist\n";
				exit(2);
			}

		}

		if($diff !== '') {

			if($selectedFile !== \dev\TestJobLib::PATTERN) {
				echo "Error: diff only bounds file='".\dev\TestJobLib::PATTERN."', the other tests are not read from a diff\n";
				exit(2);
			}

			$paths = \dev\TestDiffLib::getPaths($diff);

			if($paths === NULL) {
				echo "Error: diff='".$diff."' names neither a commit, nor a patch, nor a file of the repository\n";
				exit(2);
			}

			$sentinels = \dev\TestDiffLib::getSentinels($paths);
			\dev\TestLib::$paths = array_keys($sentinels);

		}

		if($selectedMethod !== '') {

			$methods = explode(',', $selectedMethod);
			$unknown = \dev\TestLib::getUnknownMethods($packages, $selectedFile, $methods);

			if($unknown !== []) {
				echo "Error: No selected test has a method '".implode("', '", $unknown)."'\n";
				exit(2);
			}

			\dev\TestLib::$methods = $methods;

		}

		// Une passe répartie se reconnait dans dev/test:lock, ses processus nommant le sien.
		$label = 'package='.$selectedPackage.' file='.$selectedFile;

		if($selectedMethod !== '') {
			$label .= ' method='.$selectedMethod;
		}

		if($jobs > 1) {
			$label .= ' jobs='.$jobs;
		}

		if($diff !== '') {
			$label .= ' diff='.$diff;
		}

		if($counters !== '') {
			$label .= ', in the run of pid '.posix_getppid();
		}

		\dev\TestLockLib::take(\dev\TestLockLib::getPassKind($selectedFile), $label);

		if($counters === '') {
			\dev\TestLockLib::startFollowing($label);
		}

		\dev\TestLib::watchFatalError();

		$start = microtime(TRUE);

		\dev\TestLib::startOutput();

		if($selectedMethod !== '') {
			echo 'Passe bornée à method='.$selectedMethod.' : les autres méthodes ne sont pas jouées.'."\n\n";
		}

		if($diff !== '') {

			echo 'Passe bornée à diff='.$diff.' : '.count($sentinels).' sentinelle(s) pour '.count($paths).' fichier(s). La passe complète reste celle de la porte de push.'."\n";

			foreach(array_count_values(array_map(fn(string $reason) => explode(' ', $reason)[0], $sentinels)) as $rule => $count) {
				echo '  '.$rule.' '.$count."\n";
			}

			echo "\n";

		}

		if($jobs > 1) {

			$files = [];

			foreach($packages as $package) {

				foreach(\dev\TestLib::getFiles($package, $selectedFile) as $file) {
					$files[] = [$package, $file];
				}

			}

			// Chaque processus reçoit un seul fichier, déjà choisi : la borne ne se recalcule pas.
			$arguments = array_diff_key($_GET, array_flip(['package', 'file', 'jobs', 'diff']));
			$arguments['summary'] = (int)\dev\TestLib::$summary;

			// Un processus arrêté est nommé, par lui-même ou par TestJobLib, mais ses compteurs manquent :
			// la passe n'a pas de verdict, comme une passe série qu'une erreur fatale interrompt.
			if(\dev\TestJobLib::run($files, $jobs, $arguments)) {
				ob_end_flush();
				exit(255);
			}

		} else {

			foreach($packages as $package) {
				\dev\TestLib::run($package, $selectedFile);
			}

		}

		// Un processus lancé par jobs=N rend ses compteurs à celui qui l'a lancé, qui écrit seul la
		// ligne Total de la passe.
		if($counters !== '') {
			file_put_contents($counters, serialize(\dev\TestLib::getCounters()));
			ob_end_flush();
			return;
		}

		$code = \dev\TestLib::finish($start);

		// Une passe de sentinelles dit ce qu'elle n'a pas lu, à côté de son verdict (\dev\SentinelLib::getUntracked()).
		if($selectedFile === \dev\TestJobLib::PATTERN) {

			$untracked = \dev\SentinelLib::getUntracked();

			if($untracked === NULL) {
				echo 'Non lus : git ne répond pas, la liste des fichiers neufs écartés est inconnue.'."\n";
			} else if($untracked !== []) {

				echo 'Non lus : '.array_sum($untracked).' fichier(s) neuf(s) que git ne suit pas, écartés de l\'inventaire des sentinelles. `git add -N <chemin>` les y fait entrer, sans rien pousser :'."\n";

				foreach($untracked as $package => $count) {
					echo '  '.$package.' '.$count."\n";
				}

			}

		}

		if(\dev\TestLib::$failedFiles !== [] and \dev\TestLockLib::getPassKind($selectedFile) === \dev\TestLockLib::SENTINEL) {

			$crossing = \dev\TestLockLib::getCrossing($start);

			if($crossing !== NULL) {
				echo 'Un changement de schéma a croisé cette passe ('.$crossing.') : un rouge d\'une sentinelle qui lit la base se rejoue avant de se lire.'."\n";
			}

		}

		// Chaque rouge d'une passe de sentinelles dit s'il rougit aussi sur l'amont. Le rejeu lance
		// lui-même une passe, qui ne se rejoue pas.
		if($selectedFile === \dev\TestJobLib::PATTERN and \dev\TestLib::$failedFiles !== [] and \dev\TestUpstreamLib::isReplay() === FALSE) {

			$failedFiles = array_values(array_unique(\dev\TestLib::$failedFiles));

			\dev\TestLockLib::follow(\dev\TestLib::getProgress('the replay of the failed files on '.\dev\SentinelLib::getUpstream()));

			[$upstream, $verdicts] = \dev\TestUpstreamLib::getVerdicts(array_combine($failedFiles, array_map(fn(string $file) => \dev\TestLib::$failureKeys[$file] ?? [], $failedFiles)));

			echo "\n".($upstream === NULL ? 'Rouges, l\'amont ne s\'est pas relu :' : 'Rouges, rejoués sur '.\dev\SentinelLib::getUpstream().' '.substr($upstream, 0, 9).' :')."\n";

			foreach($verdicts as $file => [$verdict, $reason]) {
				echo '  '.str_pad($verdict, 14).$file.($reason === '' ? '' : ' ('.$reason.')')."\n";
			}

		}

		ob_end_flush();

		if($code !== 0) {
			exit($code);
		}

	})
	/**
	 * List the test passes and schema changes running on this machine, and the passes killed on the way
	 */
	->cli('lock', function($data) {

		$live = \dev\TestLockLib::getLive();

		if($live === []) {
			echo "Aucune passe ni changement de schéma en cours.\n";
		}

		foreach($live as $token) {
			echo \dev\TestLockLib::describe($token)."\n";
		}

		foreach(\dev\TestLockLib::getStopped() as $stopped) {
			echo "\n".$stopped;
		}

	})
	/**
	 * Wait for the running test passes, before a schema change made outside dev/module
	 */
	->cli('wait', function($data) {

		\dev\TestLockLib::wait(\dev\TestLockLib::TEST);

		echo "Aucune passe en cours.\n";

	})
	/**
	 * Play a schema change written by hand, read from the standard input, once the running test passes are over
	 */
	->cli('schema', function($data) {

		$label = GET('label');
		$script = stream_isatty(STDIN) ? '' : stream_get_contents(STDIN);

		if($label === '') {
			echo "Error: label is required, the name of the migration file whose block is played\n";
			exit(2);
		}

		if($script === '') {
			echo "Error: the commands to play are read from the standard input, which is empty\n";
			exit(2);
		}

		\dev\TestLockLib::take(\dev\TestLockLib::SCHEMA, $label, GET('timeout', 'int', \dev\TestLockLib::TIMEOUT));

		exit(\dev\TestLockLib::play($script));

	})
	/**
	 * Display help
	 */
	->cli('help', function($data) {

		echo "Usage: dev/test package=[package name] file=[file name] ...\n";
		echo "\n";
		echo "DESCRIPTION\n";
		echo "	Run test pages.\n";
		echo "\n";
		echo "OPTIONS\n";
		echo "	package=[package name]\n";
		echo "		The name of the package (use * for all packages).\n";
		echo "	file=[file name]\n";
		echo "		Limit the test to the specified file, or to the files matching a shell pattern.\n";
		echo "		file=*Sentinel* runs the sentinel tests only.\n";
		echo "		Several files or patterns can be separated by commas: file=Disposal,Resume.\n";
		echo "	method=[method name]\n";
		echo "		Limit the test to the specified methods of these files, with the same patterns and commas as file.\n";
		echo "		A name that no selected test has is refused.\n";
		echo "	jobs=[number]\n";
		echo "		Runs the files in that many processes at once, one process per file, with the same Total line\n";
		echo "		and exit status as a run in a single process. Only accepted with file='*Sentinel*', since the\n";
		echo "		other tests write in the database. Each process is limited to ".(\dev\TestJobLib::MEMORY / 1024)." MB of written memory (ulimit -d).\n";
		echo "	strict=1\n";
		echo "		A transaction left in an unexpected state fails the test instead of raising a warning.\n";
		echo "	summary=0|1\n";
		echo "		1 prints only the failed classes, the missing fixtures and the grouped warnings, without colours,\n";
		echo "		then the Total line. 0 prints every class. Defaults to 1 when the output is not a terminal.\n";
		echo "\n";
		echo "EXIT STATUS\n";
		echo "	0 if every test passed, 1 if a test failed or could not start, 2 if no test ran, including\n";
		echo "	an unknown package, an unknown argument or a refused value.\n";
		echo "	255 if a fatal error such as an exhausted memory_limit stopped the run: no Total line,\n";
		echo "	two FATAL ERROR lines name the test that was running and the error.\n";
		echo "	A run that was killed says nothing. The same command, run again, starts with a STOPPED line that\n";
		echo "	names the test it was in, and dev/test:lock lists the runs killed in the last 24 hours.\n";
		echo "\n";
		echo "SCHEMA CHANGE\n";
		echo "	dev/test:schema label=[migration file] <<'JOUER' … JOUER\n";
		echo "		Waits for the running test passes, holds the schema token so that no pass starts meanwhile,\n";
		echo "		then plays the shell commands read from the standard input with bash -e.\n";
		echo "		Exits with their status, or 2 when the label or the commands are missing or the wait timed out.\n";
		echo "		timeout=[seconds] shortens the wait, ".\dev\TestLockLib::TIMEOUT." s by default.\n";
		echo "	dev/test:lock lists the passes and schema changes running on this machine.\n";

	});
?>

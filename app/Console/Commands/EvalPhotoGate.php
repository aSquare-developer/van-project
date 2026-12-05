<?php

namespace App\Console\Commands;

use App\Services\PhotoGate;
use App\Services\PhotoPreprocessor;
use Illuminate\Console\Command;
use Throwable;

class EvalPhotoGate extends Command
{
    protected $signature = 'gate:eval {folder : Folder with good/ and bad/ subfolders of photos} {--gate=shelf : Gate name from config/inspections.php}';

    protected $description = 'Run every photo through the real Roboflow gate once and tabulate errors at thresholds 0.50 to 0.95';

    public function handle(PhotoGate $gate, PhotoPreprocessor $preprocessor): int
    {
        $settings = config('inspections.gates.'.$this->option('gate'));
        $folder = rtrim((string) $this->argument('folder'), '/');
        if (! is_array($settings)) {
            $this->error('Unknown gate "'.$this->option('gate').'".');

            return self::FAILURE;
        }
        $settings['min_confidence'] = 0.5;
        $answers = ['good' => [], 'bad' => []];
        $failures = 0;
        foreach (array_keys($answers) as $kind) {
            $files = glob($folder.'/'.$kind.'/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
            foreach ($files as $file) {
                try {
                    $verdict = $gate->evaluate(null, $settings, $preprocessor->process((string) file_get_contents($file)));
                } catch (Throwable $exception) {
                    $verdict = ['error' => class_basename($exception), 'detail' => 'could not be prepared'];
                }
                if (isset($verdict['error'])) {
                    $failures++;
                    $this->warn(basename($file).': '.$verdict['error'].' ('.($verdict['detail'] ?? '').') - skipped');

                    continue;
                }
                $answers[$kind][basename($file)] = ['class' => $verdict['class'], 'confidence' => $verdict['confidence']];
                $this->line($kind.'/'.basename($file).': '.$verdict['class'].' '.number_format($verdict['confidence'] * 100, 1).'%');
            }
        }
        if ($answers['good'] === [] && $answers['bad'] === []) {
            $this->error('No photos found in '.$folder.'/good and '.$folder.'/bad.');

            return self::FAILURE;
        }
        $accepts = fn (array $answer, float $threshold): bool => $answer['class'] === $settings['accept_class'] && $answer['confidence'] >= $threshold - 0.000001;
        $rows = [];
        for ($threshold = 0.5; $threshold <= 0.95 + 0.000001; $threshold += 0.05) {
            $badPassed = count(array_filter($answers['bad'], fn (array $answer): bool => $accepts($answer, $threshold)));
            $goodRejected = count(array_filter($answers['good'], fn (array $answer): bool => ! $accepts($answer, $threshold)));
            $rows[] = [number_format($threshold, 2), $badPassed.' of '.count($answers['bad']), $goodRejected.' of '.count($answers['good'])];
        }
        $this->newLine();
        $this->table(['Threshold', 'bad passed as '.$settings['accept_class'], 'good rejected'], $rows);
        if ($failures > 0) {
            $this->warn($failures.' photo(s) were skipped because of errors; the table does not include them.');
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}

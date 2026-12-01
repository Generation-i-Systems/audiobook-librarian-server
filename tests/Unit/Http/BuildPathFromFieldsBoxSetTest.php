<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\Controllers\Admin\BookAjaxController;
use App\Http\Controllers\Admin\BookPathController;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BuildPathFromFieldsBoxSetTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string}>
     */
    public static function controllers(): array
    {
        return [
            'path controller' => [BookPathController::class, 'buildPathFromFields'],
            'ajax controller' => [BookAjaxController::class, 'buildPathFromFields'],
        ];
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('controllers')]
    public function testBoxSetNumbersArePaddedLikeTheImporterDoes(string $controller, string $method): void
    {
        $request = Request::create('/books/build-path-from-fields', 'POST', [
            'genre' => 'Fantasy',
            'author' => 'Ann Author',
            'series' => 'Guardians',
            'seriesNumber' => '1-3',
            'title' => 'Omnibus',
        ]);

        $response = app($controller)->{$method}($request);

        $this->assertSame(
            'Fantasy' . DIRECTORY_SEPARATOR . 'Ann Author' . DIRECTORY_SEPARATOR . 'Guardians' . DIRECTORY_SEPARATOR . '01-03 Omnibus',
            $response->getData(true)['directoryPath']
        );
    }

    /**
     * @param class-string $controller
     */
    #[DataProvider('controllers')]
    public function testASingleNumberIsStillJustPadded(string $controller, string $method): void
    {
        $request = Request::create('/x', 'POST', ['series' => 'Guardians', 'seriesNumber' => '4', 'title' => 'Book']);

        $response = app($controller)->{$method}($request);

        $this->assertSame('Guardians' . DIRECTORY_SEPARATOR . '04 Book', $response->getData(true)['directoryPath']);
    }
}

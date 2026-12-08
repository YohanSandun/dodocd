<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\AppDb;

use Dodo\AppDb\SqlSplitter;
use Dodo\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SqlSplitterTest extends TestCase
{
    /** @return list<string> */
    private static function sql(string $script): array
    {
        return array_column(SqlSplitter::split($script), 'sql');
    }

    public function testSplitsOnSemicolonsWithStartingLines(): void
    {
        $script = "CREATE TABLE a (id INT);\nINSERT INTO a VALUES (1);\n\n  UPDATE a SET id = 2;";

        $this->assertSame([
            ['sql' => 'CREATE TABLE a (id INT)', 'line' => 1],
            ['sql' => 'INSERT INTO a VALUES (1)', 'line' => 2],
            ['sql' => 'UPDATE a SET id = 2', 'line' => 4],
        ], SqlSplitter::split($script));
    }

    public function testKeepsAFinalStatementWithoutDelimiter(): void
    {
        $this->assertSame(['SELECT 1', 'SELECT 2'], self::sql("SELECT 1;\nSELECT 2\n"));
    }

    public function testSkipsEmptyStatements(): void
    {
        $this->assertSame([], SqlSplitter::split(";;\n ; \n"));
        $this->assertSame([], SqlSplitter::split(''));
        $this->assertSame(['SELECT 1'], self::sql(';SELECT 1;;'));
    }

    public static function quotedDelimiters(): array
    {
        return [
            'single quotes' => ["INSERT INTO t VALUES ('a;b');", "INSERT INTO t VALUES ('a;b')"],
            'double quotes' => ['INSERT INTO t VALUES ("a;b");', 'INSERT INTO t VALUES ("a;b")'],
            'backticks' => ['SELECT `odd;name` FROM t;', 'SELECT `odd;name` FROM t'],
            'doubled quote' => ["SELECT 'it''s; fine';", "SELECT 'it''s; fine'"],
            'backslash escape' => ["SELECT 'a\\'; b';", "SELECT 'a\\'; b'"],
            'comment markers in a string' => ["SELECT '-- no # comment /* here */';", "SELECT '-- no # comment /* here */'"],
        ];
    }

    #[DataProvider('quotedDelimiters')]
    public function testIgnoresDelimitersInsideQuotes(string $script, string $expected): void
    {
        $this->assertSame([$expected], self::sql($script));
    }

    public function testBackslashDoesNotEscapeInsideBackticks(): void
    {
        $this->assertSame(['SELECT `a\\`', 'SELECT 2'], self::sql('SELECT `a\\`; SELECT 2;'));
    }

    public function testDropsComments(): void
    {
        $script = "-- header; with a semicolon\n"
            . "# hash comment;\n"
            . "SELECT 1; -- trailing?\n"
            . "SELECT /* inline; */ 2;\n"
            . "/* multi\n   line; */\n"
            . "SELECT 3;";

        $this->assertSame(['SELECT 1', 'SELECT   2', 'SELECT 3'], self::sql($script));
    }

    /** "?" or ":name" inside a comment would become a PDO placeholder, so comments must not reach PDO. */
    public function testPlaceholdersInCommentsDoNotSurvive(): void
    {
        $this->assertSame(['UPDATE t SET a = 1'], self::sql("UPDATE t SET a = 1; -- why? :because\n"));
    }

    public function testDoubleDashNeedsWhitespaceToStartAComment(): void
    {
        $this->assertSame(['SELECT 5--1', 'SELECT 2'], self::sql("SELECT 5--1;\nSELECT 2;"));
        $this->assertSame(['SELECT 1'], self::sql('SELECT 1; --'));
    }

    public function testBlockCommentSeparatesTokens(): void
    {
        $this->assertSame(['SELECT 1'], self::sql('SELECT/*x*/1;'));
    }

    public function testKeepsExecutableComments(): void
    {
        $this->assertSame(['/*!40101 SET NAMES utf8mb4 */', 'SELECT 1'], self::sql("/*!40101 SET NAMES utf8mb4 */;\nSELECT 1;"));
    }

    public function testHonoursDelimiterDirective(): void
    {
        $script = "DELIMITER $$\n"
            . "CREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\n  SELECT 2;\nEND$$\n"
            . "DELIMITER ;\n"
            . "CALL p();\n";

        $this->assertSame([
            ['sql' => "CREATE PROCEDURE p()\nBEGIN\n  SELECT 1;\n  SELECT 2;\nEND", 'line' => 2],
            ['sql' => 'CALL p()', 'line' => 8],
        ], SqlSplitter::split($script));
    }

    public function testDelimiterDirectiveIsCaseInsensitiveAndOnlyAtLineStart(): void
    {
        $this->assertSame(['SELECT 1', 'SELECT 2'], self::sql("delimiter //\nSELECT 1//\nSELECT 2//"));
        $this->assertSame(["SELECT 'DELIMITER //'"], self::sql("SELECT 'DELIMITER //';"));
    }

    public function testCountsLinesInsideStringsAndComments(): void
    {
        $script = "SELECT 1;\n\n/* two\nlines */\nSELECT 'a\nb';\nSELECT 3;";

        $this->assertSame([1, 5, 7], array_column(SqlSplitter::split($script), 'line'));
    }

    public function testUnterminatedStringRunsToTheEnd(): void
    {
        $this->assertSame(["SELECT 'abc; SELECT 2;"], self::sql("SELECT 'abc; SELECT 2;"));
    }

    public function testNormalizeStripsBomAndLineEndings(): void
    {
        $this->assertSame("SELECT 1;\nSELECT 2;\n", SqlSplitter::normalize("\xEF\xBB\xBFSELECT 1;\r\nSELECT 2;\r"));
    }

    public function testSplitHandlesWindowsLineEndings(): void
    {
        $this->assertSame([
            ['sql' => 'SELECT 1', 'line' => 1],
            ['sql' => 'SELECT 2', 'line' => 2],
        ], SqlSplitter::split("\xEF\xBB\xBFSELECT 1;\r\nSELECT 2;\r\n"));
    }
}

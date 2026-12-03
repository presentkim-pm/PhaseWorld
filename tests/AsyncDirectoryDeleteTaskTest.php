<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use PHPUnit\Framework\TestCase;

final class AsyncDirectoryDeleteTaskTest extends TestCase{

    public function testDeletesTheDirectoryRecursively() : void{
        $root = sys_get_temp_dir() . "/phaseworld-delete-" . bin2hex(random_bytes(6));
        mkdir($root . "/a/b", 0777, true);
        file_put_contents($root . "/file.txt", "x");
        file_put_contents($root . "/a/b/deep.txt", "y");

        (new AsyncDirectoryDeleteTask($root))->onRun();

        self::assertDirectoryDoesNotExist($root);
    }

    public function testDeleteDirectoryReturnsNoFailureWhenEverythingIsDeleted() : void{
        $root = sys_get_temp_dir() . "/phaseworld-delete-" . bin2hex(random_bytes(6));
        mkdir($root . "/a", 0777, true);
        file_put_contents($root . "/a/file.txt", "x");

        self::assertSame([], AsyncDirectoryDeleteTask::deleteDirectory($root));
        self::assertDirectoryDoesNotExist($root);
    }

    public function testDeleteDirectoryReportsWhatItCouldNotDelete() : void{
        if(function_exists("posix_geteuid") && posix_geteuid() === 0){
            self::markTestSkipped("root can delete from a read-only directory");
        }

        $root = sys_get_temp_dir() . "/phaseworld-delete-" . bin2hex(random_bytes(6));
        mkdir($root . "/locked", 0777, true);
        file_put_contents($root . "/locked/file.txt", "x");
        file_put_contents($root . "/free.txt", "y");
        chmod($root . "/locked", 0555);

        try{
            $failed = AsyncDirectoryDeleteTask::deleteDirectory($root);
            self::assertContains($root . "/locked/file.txt", $failed);
            self::assertFileDoesNotExist($root . "/free.txt");
        }finally{
            chmod($root . "/locked", 0777);
            AsyncDirectoryDeleteTask::deleteDirectory($root);
        }
    }

    public function testMissingDirectoryIsIgnored() : void{
        $this->expectNotToPerformAssertions();
        (new AsyncDirectoryDeleteTask(sys_get_temp_dir() . "/phaseworld-missing-" . bin2hex(random_bytes(6))))->onRun();
    }
}

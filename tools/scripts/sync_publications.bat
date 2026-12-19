@echo off
setlocal
set "PHP_EXE=C:\OSPanel\modules\php\PHP_8.1\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php"
"%PHP_EXE%" "%~dp0sync_publications.php" %*
endlocal

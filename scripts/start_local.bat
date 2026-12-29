@echo off
setlocal

set "PHP_EXE=C:\xampp\php\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php"

"%PHP_EXE%" -S 127.0.0.1:8080 -t . scripts\dev-server.php

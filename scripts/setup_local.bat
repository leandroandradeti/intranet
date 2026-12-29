@echo off
setlocal

set "PHP_EXE=C:\xampp\php\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php"

if not exist .env copy .env.example .env
"%PHP_EXE%" scripts\setup_local.php

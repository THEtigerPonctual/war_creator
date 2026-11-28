@echo off
title War Creator — Warhammer Battle V6 (PHP)
set PHP_BIN=php
where php >nul 2>nul
if errorlevel 1 (
    if exist "C:\xampp\php\php.exe" (
        set PHP_BIN=C:\xampp\php\php.exe
    ) else (
        echo [ERREUR] PHP introuvable dans le PATH ni dans C:\xampp\php\php.exe
        pause
        exit /b 1
    )
)
echo Demarrage de War Creator sur http://127.0.0.1:8080 ...
start "" "http://127.0.0.1:8080"
"%PHP_BIN%" -S 127.0.0.1:8080 -t "%~dp0public"

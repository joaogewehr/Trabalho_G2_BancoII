@echo off
setlocal
set "PHP=C:\xampp\php\php.exe"
set "PHP_MONGODB_DLL=C:\xampp\php\ext\php_mongodb.dll"

if not exist "%PHP%" (
    echo PHP do XAMPP nao encontrado em "%PHP%".
    pause
    exit /b 1
)

if not exist "%PHP_MONGODB_DLL%" (
    echo Extensao MongoDB nao encontrada em "%PHP_MONGODB_DLL%".
    pause
    exit /b 1
)

set "PHP_MONGODB_OPTION="
"%PHP%" -r "exit(extension_loaded('mongodb') ? 0 : 1);"
if errorlevel 1 set "PHP_MONGODB_OPTION=-d extension=%PHP_MONGODB_DLL%"

"%PHP%" %PHP_MONGODB_OPTION% -r "exit(extension_loaded('mongodb') ? 0 : 1);"
if errorlevel 1 (
    echo Extensao MongoDB nao encontrada. Habilite mongodb no PHP ou instale o driver compativel.
    pause
    exit /b 1
)

echo Meu Tempo disponivel em http://127.0.0.1:8000
echo Pressione Ctrl+C para encerrar o servidor.
"%PHP%" %PHP_MONGODB_OPTION% -S 127.0.0.1:8000 -t public

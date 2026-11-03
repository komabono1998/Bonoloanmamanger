@echo off
rem Right-click > Run as administrator. Makes Windows take a verified backup of the system every night at 02:00,
rem whether or not anyone is signed in. (Backups are listed in Backup & Recovery; set "Also copy every backup to this
rem folder" in Settings > Backup to keep a second copy on a USB disk, network drive or cloud-synced folder.)
set PHP=C:\xampp\php\php.exe
set APP=%~dp0..\..
schtasks /Create /F /TN "Bono Loan Manager nightly backup" /SC DAILY /ST 02:00 /RL HIGHEST /TR "\"%PHP%\" \"%APP%\tools\scheduled_backup.php\""
echo.
echo Test it now:  "%PHP%" "%APP%\tools\scheduled_backup.php"
pause

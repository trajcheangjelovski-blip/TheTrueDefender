@echo off
REM TheTrueDefender news POLLER. Scheduled every 5 minutes, single instance.
REM Runs the Claude writer ONLY when check_fresh.py finds a fresh, non-duplicate
REM source story (exit 0). Otherwise it skips the cycle without spending Claude.
REM Full python path on purpose: the bare "python" hits the Windows Store stub in
REM Task Scheduler's non-interactive session and fails silently.
set "PYEXE=C:\Users\Angjelovski\AppData\Local\Programs\Python\Python315\python.exe"
cd /d "C:\Users\Angjelovski\TheTrueDefender"
if not exist "worker\logs" mkdir "worker\logs"

"%PYEXE%" "worker\scripts\check_fresh.py" >> "worker\logs\news.log" 2>&1
if errorlevel 1 (
  echo ==== %DATE% %TIME% no fresh story - skipped ==== >> "worker\logs\news.log"
  exit /b 0
)

echo ==== %DATE% %TIME% START news ==== >> "worker\logs\news.log"
call "C:\Users\Angjelovski\AppData\Roaming\npm\claude.cmd" -p "Use the ttd-editor skill in mode: news" --model sonnet --dangerously-skip-permissions >> "worker\logs\news.log" 2>&1
echo ==== %DATE% %TIME% END news (exit %ERRORLEVEL%) ==== >> "worker\logs\news.log"

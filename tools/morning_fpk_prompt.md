# Morning Fanpage Karma import — unattended run

You are running headless on the office machine as the morning courier. Work alone,
do not ask questions. Goal: carry today's Fanpage Karma rival-post data to the
portal. Keep it under ~10 minutes.

## Steps

1. Open the Playwright browser (the profile is already logged into Fanpage Karma
   as the user) and navigate to `https://www.fanpagekarma.com/` → open the
   dashboard (it tracks Shah Cement, Crown, AKS, BSRM, KSRM).
2. Trigger the dashboard **Export → CSV** download (it arrives as a .zip saved
   into the `.playwright-mcp` downloads area of the repo working directory
   `D:\Documents\Desktop\anwar-social-listening`).
3. Unzip it (Python's zipfile via Bash is fine). Find every CSV whose name
   mentions competitor posts (e.g. `3_Best competitor posts.csv`,
   `4_Weakest competitor posts.csv`) and the followers chart CSV if present
   (`Followers by profile`).
4. POST each CSV to the portal:
   `curl -s -F "csv[]=@<file>" "https://174.138.29.159.nip.io/fpk-import.php?token=$ANWAR_RELAY_TOKEN"`
   (ANWAR_RELAY_TOKEN is set as a machine environment variable; if it is empty,
   stop and report that.)
5. Verify each response says `"ok":true` and note the per-file `posts` /
   `skipped` counts. Duplicates being skipped is normal and fine.
6. If Fanpage Karma asks for a login (session expired), do NOT try passwords —
   finish with a clear message that the FPK session needs a human re-login.

Finish with a one-line summary: how many posts imported, how many skipped.

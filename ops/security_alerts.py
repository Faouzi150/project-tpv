"""Cron (every five minutes, MAILTO or log collector): emit counts, never event data."""
import json
from collections import Counter
from datetime import datetime, timedelta, timezone
from pathlib import Path


def alerts(log_dir, end):
    start = end - timedelta(minutes=5)
    counts = Counter()
    for day in sorted({start.date(), end.date()}):
        path = log_dir / f'app-{day}.log'
        if not path.exists():
            continue
        with path.open(encoding='utf-8') as stream:
            for line in stream:
                try:
                    event = json.loads(line)
                    if not start <= datetime.fromisoformat(event['ts']) < end:
                        continue
                    if event['level'] == 'error':
                        counts['internal errors'] += 1
                    elif event['msg'] == 'auth.lockout':
                        counts['account lockouts'] += 1
                    elif event['msg'] == 'security.access_changed':
                        counts['access changes'] += 1
                    elif event['msg'] == 'request.rate_limited':
                        counts['exhausted request budgets'] += 1
                    elif event['msg'] == 'request.denied':
                        counts['requests denied'] += 1
                except (KeyError, ValueError, TypeError):
                    continue
    thresholds = {'internal errors': 3, 'account lockouts': 1, 'exhausted request budgets': 1, 'requests denied': 5, 'access changes': 3}
    return [f'Transport security: {count} {kind} in five minutes (UTC).'
            for kind, count in counts.items() if count >= thresholds[kind]]


if __name__ == '__main__':
    now = datetime.now(timezone.utc)
    end = now.replace(minute=now.minute // 5 * 5, second=0, microsecond=0)
    for alert in alerts(Path(__file__).resolve().parents[1] / 'storage/logs', end):
        print(alert)

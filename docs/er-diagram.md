# ER図

打刻イベント(punches)を一次データとし、勤怠・集計はそこから導出する方針([ADR-0003](adr/0003-punches-as-source-of-truth.md))。

```mermaid
erDiagram
    users ||--o{ punches : "打刻する"
    users ||--o{ correction_requests : "申請する"
    users ||--o{ correction_requests : "承認する (reviewer)"
    users ||--o{ users : "上長 (manager)"
    users ||--o{ closings : "締めを実行する"
    users ||--o{ audit_logs : "操作する (actor)"
    users ||--o{ assignments : "アサインされる"
    correction_requests ||--o{ punches : "承認により生成・更新"

    users {
        bigint id PK
        string name
        string email UK
        string password
        string role "employee | manager | admin"
        bigint manager_id FK "上長。nullable"
        timestamp deactivated_at "無効化日時。nullable"
        timestamps created_at_updated_at
    }

    punches {
        bigint id PK
        bigint user_id FK
        string type "clock_in | clock_out | break_start | break_end"
        timestamp punched_at "UTC保存・JST判定"
        date work_date "所属する勤務日 (JST基準)"
        string source "web | correction"
        string work_location "office | client | remote"
        bigint correction_request_id FK "修正由来の場合。nullable"
        timestamp deleted_at "論理削除 (修正で無効化)。nullable"
        timestamps created_at_updated_at
    }

    correction_requests {
        bigint id PK
        bigint user_id FK "申請者"
        date work_date "対象勤務日"
        json before_punches "申請時点の打刻スナップショット"
        json after_punches "希望する打刻内容"
        text reason "申請理由 (必須)"
        string status "pending | approved | rejected"
        bigint reviewed_by FK "承認/差戻し者。nullable"
        timestamp reviewed_at "nullable"
        text review_comment "差戻し理由等。nullable"
        timestamps created_at_updated_at
    }

    assignments {
        bigint id PK
        bigint user_id FK
        string client_name "常駐先名"
        date starts_on
        date ends_on "nullable (継続中)"
        int settlement_min_hours "精算幅下限。nullable"
        int settlement_max_hours "精算幅上限。nullable"
        timestamps created_at_updated_at
    }

    closings {
        bigint id PK
        string year_month "YYYY-MM。UK"
        timestamp closed_at
        bigint closed_by FK
        timestamp reopened_at "締め解除日時。nullable"
        bigint reopened_by FK "nullable"
        timestamps created_at_updated_at
    }

    audit_logs {
        bigint id PK
        bigint actor_id FK "操作者"
        string action "punch.created | correction.approved など"
        string auditable_type
        bigint auditable_id
        json before "nullable"
        json after "nullable"
        timestamp created_at
    }
```

## 設計メモ

- **punches.work_date**: 日跨ぎ勤務のため「打刻の暦日」と「所属する勤務日」を分離する。出勤打刻の JST 日付を勤務日とし、対応する退勤・休憩打刻は同じ勤務日に紐づける
- **勤怠(日次・月次)のテーブルは持たない**: 労働時間・残業・深夜はすべて punches からの導出値。集計ロジックはドメインサービスに集約し、テストで固める(締め済み月のスナップショット保存は将来の拡張ポイントとして ADR に記録)
- **punches.deleted_at**: 修正申請の承認で打刻を「消す」場合も物理削除しない。監査ログと合わせて変更履歴を追跡可能にする
- **closings は全社単位**: 締めは year_month 単位で全社員に適用(部署別締めはスコープ外)
- **punches は assignments への外部キーを持たない**: 勤務日とアサイン期間の突合で導出できるため。打刻(事実)がアサイン(契約情報)に依存しない構造を保つことで、アサインの登録漏れ・後日修正があっても打刻は無効にならない([ADR-0007](adr/0007-ses-single-fact-two-views.md))。同一ユーザーのアサイン期間はDB制約とアプリ双方で重複を禁止する
- **audit_logs は追記専用**: UPDATE / DELETE を発行しない。外部キーには ON DELETE RESTRICT を用い、参照先の消失を防ぐ

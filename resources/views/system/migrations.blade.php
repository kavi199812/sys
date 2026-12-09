@extends('layouts.app')
@section('title', __('lang_v1.database_migrations'))

@section('content')
<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">
        @lang('lang_v1.database_migrations')
        <small class="tw-text-sm md:tw-text-base tw-text-gray-700 tw-font-semibold">Run pending database schema updates after code deployment</small>
    </h1>
</section>

<section class="content">
    <div class="row">
        <div class="col-md-6 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon {{ count($pendingMigrations) > 0 ? 'bg-yellow' : 'bg-green' }}">
                    <i class="fa {{ count($pendingMigrations) > 0 ? 'fa-exclamation-triangle' : 'fa-check-circle' }}"></i>
                </span>
                <div class="info-box-content">
                    <span class="info-box-text">Pending Migrations</span>
                    <span class="info-box-number">{{ count($pendingMigrations) }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-sm-6">
            <div class="info-box">
                <span class="info-box-icon bg-aqua">
                    <i class="fa fa-database"></i>
                </span>
                <div class="info-box-content">
                    <span class="info-box-text">Applied Migrations</span>
                    <span class="info-box-number">{{ count($appliedMigrations) }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="row" style="margin-bottom: 18px;">
        <div class="col-sm-12">
            <div class="callout {{ count($pendingMigrations) > 0 ? 'callout-warning' : 'callout-success' }}" style="margin-bottom: 0; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px;">
                <div>
                    @if(count($pendingMigrations) > 0)
                        <h4 style="margin: 0 0 4px;"><i class="fa fa-exclamation-triangle"></i> {{ count($pendingMigrations) }} Pending Migration(s) Found</h4>
                        <small>Click <strong>Run Pending Migrations</strong> to create missing tables/columns safely without affecting existing data.</small>
                    @else
                        <h4 style="margin: 0 0 4px;"><i class="fa fa-check-circle"></i> Database Schema Is Up To Date</h4>
                        <small>All migration files have already been applied to this database.</small>
                    @endif
                </div>
                <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                    <form method="POST" action="{{ route('system.migrations.run') }}" id="run_migrations_form" style="margin: 0;">
                        @csrf
                        <button type="button" id="run_migrations_btn" class="btn {{ count($pendingMigrations) > 0 ? 'btn-warning' : 'btn-primary' }} btn-lg">
                            <i class="fa fa-play-circle"></i> @lang('lang_v1.run_pending_migrations')
                        </button>
                    </form>
                    <form method="POST" action="{{ route('system.migrations.clear_cache') }}" style="margin: 0;">
                        @csrf
                        <button type="submit" class="btn btn-default btn-lg">
                            <i class="fa fa-broom"></i> @lang('lang_v1.clear_application_cache')
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    @if(session('migration_output'))
        @component('components.widget', ['class' => 'box-info', 'title' => 'Execution Output'])
            <pre style="margin: 0; background: #0f172a; color: #e2e8f0; padding: 14px; border-radius: 6px; font-size: 12.5px; max-height: 280px; overflow-y: auto;">{{ session('migration_output') }}</pre>
        @endcomponent
    @endif

    <div class="row">
        <div class="col-md-6">
            @component('components.widget', ['class' => count($pendingMigrations) > 0 ? 'box-warning' : 'box-success', 'title' => 'Pending Migrations (' . count($pendingMigrations) . ')'])
                @if(count($pendingMigrations) > 0)
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th style="width: 50px;">#</th>
                                <th>Migration File</th>
                                <th style="width: 100px;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($pendingMigrations as $idx => $migration)
                                <tr>
                                    <td>{{ $idx + 1 }}</td>
                                    <td><code>{{ $migration }}</code></td>
                                    <td><span class="label label-warning">Pending</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="text-muted" style="margin: 0;">No pending migrations.</p>
                @endif
            @endcomponent
        </div>

        <div class="col-md-6">
            @component('components.widget', ['class' => 'box-primary', 'title' => 'Applied Migrations (' . count($appliedMigrations) . ')'])
                <div style="max-height: 420px; overflow-y: auto;">
                    <table class="table table-bordered table-condensed">
                        <thead>
                            <tr>
                                <th>Migration File (Latest First)</th>
                                <th style="width: 90px;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($appliedMigrations as $migration)
                                <tr>
                                    <td><code>{{ $migration }}</code></td>
                                    <td><span class="label label-success">Applied</span></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="2" class="text-center text-muted">No migrations recorded yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endcomponent
        </div>
    </div>
</section>
@endsection

@section('javascript')
<script type="text/javascript">
$(document).ready(function() {
    $('#run_migrations_btn').on('click', function() {
        swal({
            title: 'Run Pending Database Migrations?',
            text: 'This runs Laravel migrations (--force) to update the database schema without erasing existing data.',
            icon: 'warning',
            buttons: true,
        }).then(function(willRun) {
            if (willRun) {
                $('#run_migrations_form').submit();
            }
        });
    });
});
</script>
@endsection

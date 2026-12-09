<div class="auto-copy-posts-for-wordpress wrap">
	@if (!empty($notice))
		<div class="notice notice-success is-dismissible"><p>{{ $notice }}</p></div>
	@endif
	<div class="header">
		<h2>Auto Copy Posts for WordPress</h2>
		<p>A simple WordPress plugin that can sync posts from one WordPress site to another using the REST API.</p> 
	</div>
	<div class="actions">
		<form method="post" action="{{ admin_url('options-general.php?page=auto-copy-posts-wordpress') }}" style="display:inline">
			@php
				wp_nonce_field('auto_copy_posts_dispatch');
			@endphp
			<input type="hidden" name="auto_copy_posts_action" value="dispatch" />
			<button type="submit" class="button button-primary">Run Manual Sync</button>
		</form>
		<form method="post" action="{{ admin_url('options-general.php?page=auto-copy-posts-wordpress') }}" style="display:inline" onsubmit="return confirm('Permanently delete every synced post? This cannot be undone.');">
			@php
				wp_nonce_field('auto_copy_posts_delete');
			@endphp
			<input type="hidden" name="auto_copy_posts_action" value="delete" />
			<button type="submit" class="button button-secondary">Delete Synced Posts</button>
		</form>
	</div>
	<form id="settings-form" action="options.php" method="post">
	@php
		settings_fields('auto_copy_posts_wordpress');
		do_settings_sections('auto-copy-posts-wordpress');
	@endphp
		<button id="add-post-type" class="button button-secondary">Add post type</button>
	@php
		submit_button('Save Settings');
	@endphp
	</form>
	<h2>Synced Posts</h2>
	<table class="wp-list-table widefat fixed striped posts">
		<thead>
			<tr>
				<th scope="col" class="manage-column">ID</th>
				<th scope="col" class="manage-column">Date</th>
				<th scope="col" class="manage-column">Title</th>
				<th scope="col" class="manage-column"></th>
			</tr>
		</thead>
		<tbody id="the-list">
			@foreach ($posts as $post)
			<tr id="post-1">
				<td data-colname="ID">
					{{ $post->post_id }}
				</td>
				<td data-colname="Date">
					{{ $post->post_date }}
				</td>
				<td data-colname="Title">
					{{ $post->post_title }}
				</td>
				<td data-colname="View">
					<a href="{{ admin_url('post.php?post=' . (int) $post->post_id . '&action=edit') }}" target="_blank">View</a>
				</td>
			</tr>
			@endforeach
		</tbody>
	</table>
	@if (!empty($pagination))
		<div class="tablenav bottom">
			<div class="tablenav-pages"><span class="displaying-num">{{ $total_posts }} items</span> {!! $pagination !!}</div>
		</div>
	@endif
	<h3>Errors</h3>
	@if (!empty($errors))
		<blockquote>
			{!! $errors !!}
		</blockquote>
	@else
		<p>No errors logged</p>
	@endif
	<h3>About</h3>
	<p>Created by <a href="https://nickstewart.me">Nick Stewart</a>. Plugin documentation and developer guide can be found on <a href="https://github.com/nickstewart95/auto-copy-posts-for-wordpress">GitHub</a>.</p>
	<p>Running version {{ $plugin_version }}</p>
</div>
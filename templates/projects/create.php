<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <h2 class="mb-4">New Project</h2>

        <div class="card">
            <div class="card-body">
                <form method="POST" action="/projects">
                    <?= \App\Core\CSRF::field() ?>

                    <div class="form-group">
                        <label for="name">Project Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="name" name="name"
                               required maxlength="255" autofocus
                               placeholder="My Awesome Project">
                    </div>

                    <div class="form-group">
                        <label for="description">Description</label>
                        <textarea class="form-control" id="description" name="description"
                                  rows="4" maxlength="2000"
                                  placeholder="A brief description of your project (optional)"></textarea>
                    </div>

                    <div class="d-flex justify-content-between align-items-center">
                        <a href="/projects" class="text-muted">Cancel</a>
                        <button type="submit" class="btn btn-primary">
                            Create Project
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

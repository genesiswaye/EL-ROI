<?php
/**
 * Job cards for Browse Jobs (also returned by "Load More").
 * Expects $jobs (with ai_score from job_recommendations, or null) and $pdo.
 */
foreach ($jobs as $job):
?>
            <!-- Project Card 1 -->
            <div class="project-card">

                <div class="card-header">
                    <h3 class="project-title">

                        <?= htmlspecialchars($job['title']) ?>

                    </h3>
                    <p class="text-sm
                            font-semibold
                            text-[#4B2E83]
                            mt-2">

                        <?php if ($job['ai_score'] !== null): ?>
                            AI Match: <?= number_format((float) $job['ai_score'], 1) ?>%
                        <?php else: ?>
                            <span class="text-gray-400 font-normal">AI match unavailable</span>
                        <?php endif; ?>

                    </p>
                    <span class="status-badge status-open">
                        Open
                    </span>
                </div>

                <!-- <p class="project-description">

                    <?= htmlspecialchars($job['description']) ?>

                </p> -->

                <div class="posted-by">

                    <span class="posted-label">Posted by:</span>

                    <div class="role-badge role-<?= $job['role'] ?>">

                        <?= ucfirst($job['role']) ?>

                    </div>

                    <span class="poster-name">

                        <?= htmlspecialchars($job['full_name']) ?>

                    </span>
                </div>
                <?php
                $stmt = $pdo->prepare("
                    SELECT skills.name
                    FROM job_skills
                    JOIN skills ON job_skills.skill_id = skills.id
                    WHERE job_skills.job_id = ?
                    LIMIT 4
                    ");

                $stmt->execute([$job['id']]);

                $skills = $stmt->fetchAll();
                ?>
                <div class="skills-container">
                    <div class="skills-tags">

                        <?php foreach ($skills as $skill): ?>

                            <span class="skill-tag">

                                <?= htmlspecialchars($skill['name']) ?>

                            </span>

                        <?php endforeach; ?>

                    </div>
                </div>
                <div class="project-meta">

                    <div class="meta-item">
                        <svg class="input-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <line x1="6" y1="3" x2="6" y2="21"></line>
                            <line x1="18" y1="3" x2="18" y2="21"></line>
                            <line x1="6" y1="6" x2="18" y2="18"></line>
                            <line x1="4" y1="10" x2="20" y2="10"></line>
                            <line x1="4" y1="14" x2="20" y2="14"></line>
                        </svg>

                        <span>

                            ₦<?= number_format($job['budget']) ?>

                        </span>

                    </div>

                    <div class="meta-item">
                        <svg class="input-icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                            <line x1="16" y1="2" x2="16" y2="6"></line>
                            <line x1="8" y1="2" x2="8" y2="6"></line>
                            <line x1="3" y1="10" x2="21" y2="10"></line>
                        </svg>

                        <span>

                            Due: <?= date("M d, Y", strtotime($job['deadline'])) ?>

                        </span>

                    </div>

                </div>
                <div class="flex">
                    <a href="view_job.php?job_id=<?= $job['id'] ?>"
                        class="btn-view-details text-center">

                        View Details

                    </a>
                </div>

                <p class="apply-note text-center">Only students can apply</p>
            </div>
<?php endforeach; ?>

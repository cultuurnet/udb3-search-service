namespace = File.basename(File.expand_path('..', __FILE__))

namespace "#{namespace}" do
  desc "Create a debian package from the binaries."
  task :build_artifact do |task|
    FileUtils.cd(ROOT_DIR) {
      basedir        = '/var/www/openaddress-data'

      calver_version = ENV['PIPELINE_VERSION'].nil? ? Time.now.strftime("%Y.%m.%d.%H%M%S") : ENV['PIPELINE_VERSION']
      git_short_ref  = `git rev-parse --short HEAD`.strip
      version        = ENV['ARTIFACT_VERSION'].nil? ? "#{calver_version}+sha.#{git_short_ref}" : ENV['ARTIFACT_VERSION']
      artifact_name  = 'uitdatabank-openaddress-data'
      vendor         = 'publiq VZW'
      maintainer     = 'Infra publiq <infra@publiq.be>'
      license        = 'Apache-2.0'
      description    = 'UiTdatabank OpenAddress data'
      source         = ENV['SOURCE_URL'].nil? ? "" : ENV['SOURCE_URL']
      build_url      = ENV['JOB_DISPLAY_URL'].nil? ? "" : ENV['JOB_DISPLAY_URL']

      FileUtils.mkdir_p('pkg')

      system("fpm -s dir -t deb -n #{artifact_name} -v #{version} -a all -p pkg \
        --prefix #{basedir} -C data \
        --deb-user www-data --deb-group www-data \
        --description '#{description}' --url '#{source}' --vendor '#{vendor}' \
        --license '#{license}' -m '#{maintainer}' \
        --deb-field 'Pipeline-Version: #{calver_version}' \
        --deb-field 'Git-Ref: #{git_short_ref}' \
        --deb-field 'Build-Url: #{build_url}' \
        ."
      ) or exit 1
    }
  end
end
